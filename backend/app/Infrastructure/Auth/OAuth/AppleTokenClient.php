<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;

/**
 * Apple's two server-to-server calls behind App Store Review Guideline 5.1.1(v): exchange
 * the app's one-time authorization code for a refresh token at sign-in, and revoke that
 * token when the account is deleted or Apple is unlinked.
 *
 * Inert without credentials (AppleCredentials::fromConfig() is null): `exchange` returns
 * null without a request, and `revoke` reports `false` so the caller can log the skip.
 *
 * Nothing here ever logs a code, a token or a response body - only statuses and Apple's
 * `error` string.
 */
final readonly class AppleTokenClient
{
    private const TIMEOUT_SECONDS = 10;

    public function __construct(private AppleClientSecret $clientSecret) {}

    public function isConfigured(): bool
    {
        return AppleCredentials::fromConfig() !== null;
    }

    /**
     * The refresh token for `$authorizationCode`, or null when the exchange is not configured
     * or fails for any reason. A failure never fails the sign-in: the ID token has already
     * proved who the user is, and the only cost is one account Tandem cannot revoke later.
     *
     * The id_token Apple returns alongside must name `$expectedSubject`: a code minted for a
     * different Apple ID (pasted in by a caller signing in as someone else) must not attach
     * that person's token to this identity.
     */
    public function exchange(string $authorizationCode, string $expectedSubject): ?string
    {
        $credentials = AppleCredentials::fromConfig();

        if ($credentials === null) {
            return null;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post($credentials->tokenUri, [
                    'client_id' => $credentials->clientId,
                    'client_secret' => $this->clientSecret->for($credentials),
                    'code' => $authorizationCode,
                    'grant_type' => 'authorization_code',
                ]);
        } catch (ConnectionException|RuntimeException) {
            self::logExchangeFailure('unreachable_or_misconfigured', null);

            return null;
        }

        if (! $response->successful()) {
            self::logExchangeFailure(self::appleError($response->json()), $response->status());

            return null;
        }

        $refreshToken = $response->json('refresh_token');
        $idToken = $response->json('id_token');

        if (! is_string($refreshToken) || $refreshToken === '' || ! is_string($idToken)) {
            self::logExchangeFailure('malformed_response', $response->status());

            return null;
        }

        if (self::subjectOf($idToken) !== $expectedSubject) {
            self::logExchangeFailure('subject_mismatch', $response->status());

            return null;
        }

        return $refreshToken;
    }

    /**
     * Revokes the user's Apple authorization for this app. True when Apple confirmed it or
     * the token was already dead (`invalid_grant`), false when not configured. Throws on a
     * transient failure so the queued job retries.
     */
    public function revoke(string $refreshToken): bool
    {
        $credentials = AppleCredentials::fromConfig();

        if ($credentials === null) {
            return false;
        }

        $response = Http::asForm()
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->post($credentials->revokeUri, [
                'client_id' => $credentials->clientId,
                'client_secret' => $this->clientSecret->for($credentials),
                'token' => $refreshToken,
                'token_type_hint' => 'refresh_token',
            ]);

        if ($response->successful()) {
            return true;
        }

        $error = self::appleError($response->json());

        // Already revoked by the user in Settings, expired, or revoked by an earlier attempt
        // whose response was lost: there is nothing left to revoke, so retrying is pointless.
        if ($response->status() === 400 && $error === 'invalid_grant') {
            return true;
        }

        throw new RuntimeException("Apple token revocation failed with HTTP {$response->status()} ({$error}).");
    }

    private static function subjectOf(string $jwt): ?string
    {
        // Received directly from Apple over TLS in answer to our own authenticated request,
        // so its signature needs no second check; only the subject is read.
        $parts = explode('.', $jwt);

        if (count($parts) !== 3) {
            return null;
        }

        try {
            $claims = json_decode(Base64Url::decode($parts[1]), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $subject = is_array($claims) ? ($claims['sub'] ?? null) : null;

        return is_string($subject) ? $subject : null;
    }

    private static function appleError(mixed $body): string
    {
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        return is_string($error) ? $error : 'unknown';
    }

    private static function logExchangeFailure(string $reason, ?int $status): void
    {
        Log::warning('oauth.apple_code_exchange_failed', [
            'event' => 'oauth.apple_code_exchange_failed',
            'reason' => $reason,
            'status' => $status,
        ]);
    }
}
