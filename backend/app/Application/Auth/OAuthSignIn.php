<?php

declare(strict_types=1);

namespace App\Application\Auth;

use App\Domain\Auth\OAuthLinkOutcome;
use App\Domain\Auth\OAuthLinkPolicy;
use App\Domain\Auth\OAuthProvider;
use App\Domain\Shared\Clock;
use App\Domain\Users\DisplayName;
use App\Infrastructure\Auth\AccessTokenRevoker;
use App\Infrastructure\Auth\OAuth\AppleTokenClient;
use App\Infrastructure\Auth\OAuth\IdTokenVerifier;
use App\Infrastructure\Auth\OAuth\InvalidIdToken;
use App\Infrastructure\Auth\OAuth\VerifiedIdToken;
use App\Infrastructure\Auth\OAuthRateLimiter;
use App\Infrastructure\Auth\UnusablePasswordHash;
use App\Infrastructure\Outbox\OutboxWriter;
use App\Models\OAuthIdentity;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * POST /auth/oauth/{provider}: exchange a verified Google or Apple ID token for the same
 * token pair POST /auth/login returns.
 *
 * Who the token signs in as is OAuthLinkPolicy's decision (ADR 0008's carried-forward rules):
 * a known (provider, subject) signs in as its user; otherwise the email links to an existing
 * account only when the provider says it is verified; otherwise a new account is created.
 *
 * Linking to an account whose OWN email was never verified gets one more step, because that
 * account's password may not be its owner's: anyone can register an address they do not
 * control and wait (the "pre-hijacking" attack). The provider has just proved the caller
 * controls the address, so the account becomes theirs on the provider's terms - the email is
 * marked verified, the existing password is made unusable and every existing session is
 * revoked. The rightful owner loses nothing they cannot get back with a password reset; a
 * squatter loses the account.
 */
final readonly class OAuthSignIn
{
    private const APPLE_PRIVATE_RELAY_DOMAIN = '@privaterelay.appleid.com';

    public function __construct(
        private IdTokenVerifier $verifier,
        private IssueSession $issueSession,
        private OAuthRateLimiter $rateLimiter,
        private AccessTokenRevoker $accessTokens,
        private OutboxWriter $outbox,
        private Clock $clock,
        private AppleTokenClient $apple,
    ) {}

    public function execute(
        OAuthProvider $provider,
        string $idToken,
        ?string $nonce,
        OAuthProfileHints $hints,
        ?DeviceDescriptor $descriptor,
        string $ip,
        ?string $authorizationCode = null,
    ): Session {
        $this->rateLimiter->ensureNotExceeded($ip);

        try {
            $token = $this->verifier->verify($provider, $idToken, $nonce);
            $user = $this->resolveUser($token, $hints);
        } catch (InvalidIdToken $e) {
            $this->rateLimiter->hit($ip);

            // The reason, never the token (blueprint §88).
            Log::info('oauth.token_rejected', [
                'event' => 'oauth.token_rejected',
                'provider' => $provider->value,
                'reason' => $e->getMessage(),
            ]);

            throw $e;
        } catch (OAuthEmailNotVerified|OAuthEmailMissing|OAuthAccountUnavailable|InvalidCredentials $e) {
            $this->rateLimiter->hit($ip);

            throw $e;
        }

        if ($provider === OAuthProvider::Apple && $authorizationCode !== null) {
            $this->keepAppleRefreshToken($token, $authorizationCode);
        }

        return $this->issueSession->execute($user, $descriptor);
    }

    /**
     * Exchanges Apple's authorization code for the refresh token account deletion will revoke
     * (App Store Review Guideline 5.1.1(v)). Outside the sign-in transaction, because it is an
     * HTTP call, and best-effort: AppleTokenClient returns null when unconfigured or on any
     * failure, and the sign-in goes ahead regardless.
     *
     * Only when the identity holds no token yet. Revoking any one refresh token revokes the
     * user's whole authorization of the app, so one is enough, and a returning user's sign-in
     * does not pay for a round trip to Apple every time.
     */
    private function keepAppleRefreshToken(VerifiedIdToken $token, string $authorizationCode): void
    {
        $identity = OAuthIdentity::query()
            ->where('provider', OAuthProvider::Apple->value)
            ->where('subject', $token->subject)
            ->first();

        if ($identity === null || $identity->provider_refresh_token !== null) {
            return;
        }

        $refreshToken = $this->apple->exchange($authorizationCode, $token->subject);

        if ($refreshToken !== null) {
            $identity->forceFill(['provider_refresh_token' => $refreshToken])->save();
        }
    }

    private function resolveUser(VerifiedIdToken $token, OAuthProfileHints $hints): User
    {
        try {
            return $this->resolveUserOnce($token, $hints);
        } catch (UniqueConstraintViolationException) {
            // Two first sign-ins for the same person racing (a double tap, a retry through a
            // timeout): the loser's INSERT collides on oauth_identities or users.email after
            // the winner committed. Deciding again sees the winner's rows and signs in.
            return $this->resolveUserOnce($token, $hints);
        }
    }

    private function resolveUserOnce(VerifiedIdToken $token, OAuthProfileHints $hints): User
    {
        return DB::transaction(function () use ($token, $hints): User {
            $identity = OAuthIdentity::query()
                ->where('provider', $token->provider->value)
                ->where('subject', $token->subject)
                ->whereHas('user')
                ->with('user')
                ->lockForUpdate()
                ->first();

            $owner = $token->email === null
                ? null
                : User::withTrashed()->where('email', $token->email)->first();

            $ownerIsLive = $owner !== null && ! $owner->trashed() && $owner->suspended_at === null;

            $outcome = OAuthLinkPolicy::decide(
                identityKnown: $identity !== null,
                hasEmail: $token->email !== null,
                emailVerified: $token->emailVerified,
                emailOwnedByLiveAccount: $ownerIsLive,
                emailOwnedByUnavailableAccount: $owner !== null && ! $ownerIsLive,
            );

            return match ($outcome) {
                OAuthLinkOutcome::SignIn => $this->signInExisting($identity, $token),
                OAuthLinkOutcome::LinkExisting => $this->linkExisting($owner, $token),
                OAuthLinkOutcome::CreateAccount => $this->createAccount($token, $hints),
                OAuthLinkOutcome::RejectUnverifiedCollision => throw new OAuthEmailNotVerified,
                OAuthLinkOutcome::RejectUnavailable => throw new OAuthAccountUnavailable,
                OAuthLinkOutcome::RejectMissingEmail => throw new OAuthEmailMissing,
            };
        });
    }

    private function signInExisting(?OAuthIdentity $identity, VerifiedIdToken $token): User
    {
        $user = $identity?->user;

        if ($identity === null || $user === null) {
            throw new RuntimeException('OAuthLinkPolicy chose SignIn without a linked identity.');
        }

        // Same refusal as a suspended account's password sign-in: one body for every
        // "you cannot sign in", so the endpoint is not a suspension oracle.
        if ($user->suspended_at !== null) {
            throw new InvalidCredentials;
        }

        $identity->forceFill([
            // Apple lets the user rotate their relay address, and Google accounts change
            // address; the row tracks the latest for display. Lookup never uses it.
            'email' => $token->email ?? $identity->email,
            'last_used_at' => $this->clock->now(),
        ])->save();

        return $user;
    }

    private function linkExisting(?User $user, VerifiedIdToken $token): User
    {
        if ($user === null) {
            throw new RuntimeException('OAuthLinkPolicy chose LinkExisting without an owner.');
        }

        if ($user->email_verified_at === null) {
            // See the class docblock: the account becomes the provider-verified owner's.
            $now = $this->clock->now();

            $user->password_hash = UnusablePasswordHash::value();
            $user->forceFill(['email_verified_at' => $now])->save();

            $user->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => $now]);
            $this->accessTokens->revokeAllFor($user->id);

            Log::warning('security.oauth_claimed_unverified_account', [
                'event' => 'security.oauth_claimed_unverified_account',
                'user_id' => $user->id,
                'provider' => $token->provider->value,
            ]);
        }

        $this->createIdentity($user, $token);

        return $user;
    }

    private function createAccount(VerifiedIdToken $token, OAuthProfileHints $hints): User
    {
        $email = $token->email;

        if ($email === null) {
            throw new RuntimeException('OAuthLinkPolicy chose CreateAccount without an email.');
        }

        $user = new User;
        $user->email = $email;
        $user->password_hash = UnusablePasswordHash::value();
        $user->forceFill(['email_verified_at' => $token->emailVerified ? $this->clock->now() : null])->save();

        // Persisted here, in the same transaction as the account, because for Apple this is
        // the only time the name will ever be supplied (ADR 0008, carried-forward rule 2).
        $user->profile()->create([
            'display_name' => $this->displayName($token, $hints)->toString(),
            'timezone' => $hints->timezone?->toString() ?? 'UTC',
            'locale' => $hints->locale ?? 'en',
        ]);

        $this->createIdentity($user, $token);

        if (! $token->emailVerified) {
            // The same event registration writes, so the same verification email goes out.
            $this->outbox->write('User', $user->id, 'user.registered', ['user_id' => $user->id]);
        }

        return $user->refresh();
    }

    private function createIdentity(User $user, VerifiedIdToken $token): void
    {
        $user->oauthIdentities()->create([
            'provider' => $token->provider->value,
            'subject' => $token->subject,
            'email' => $token->email,
            'last_used_at' => $this->clock->now(),
        ]);
    }

    /**
     * The client's names first (Apple's first-authorization name, which the token never
     * carries), then the token's own name claims (Google), then the address's local part -
     * except for an Apple relay address, whose local part is a random string no one would
     * recognise as a name.
     */
    private function displayName(VerifiedIdToken $token, OAuthProfileHints $hints): DisplayName
    {
        $candidates = [
            trim(($hints->givenName ?? '').' '.($hints->familyName ?? '')),
            $token->name ?? '',
            trim(($token->givenName ?? '').' '.($token->familyName ?? '')),
        ];

        $email = $token->email ?? '';

        if (! str_ends_with($email, self::APPLE_PRIVATE_RELAY_DOMAIN)) {
            $candidates[] = strstr($email, '@', true) ?: '';
        }

        foreach ($candidates as $candidate) {
            try {
                return DisplayName::fromString(mb_substr($candidate, 0, 80));
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return DisplayName::fromString('Tandem member');
    }
}
