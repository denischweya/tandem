<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use App\Domain\Auth\OAuthProvider;
use App\Domain\Shared\Clock;
use JsonException;

/**
 * Verifies a Google or Apple ID token (an RS256 JWT) with ext-openssl and the provider's
 * published JWKS, and returns its claims. Blueprint §88: nothing arriving from a provider is
 * trusted unverified.
 *
 * Checked, in order: three base64url segments; header `alg` is exactly RS256 (never `none`,
 * never HS256 - an HMAC "verified" with a public key is the classic JWT forgery); a `kid` the
 * provider publishes; the signature; `iss` is one of the provider's issuers; `aud` contains one
 * of OUR client IDs (a token minted for another app is refused even though Google signed it);
 * `exp` is in the future and `iat` is not, both with CLOCK_SKEW_SECONDS of leeway; `sub` is
 * present; and the nonce, when one is in play.
 *
 * Nonce rule. Apple: the client sends Apple SHA-256(raw nonce), and sends us the raw nonce,
 * so the claim must equal hex(SHA-256(raw)) - a token replayed by someone without the raw value
 * fails. Apple's nonce is REQUIRED (config `nonce_required`), because the client always has one.
 * Google: optional, and the claim may be the raw value or its hash, whichever the client sent
 * Google. Either way, a token that carries a nonce claim is refused when no nonce is sent: it
 * was bound to a value the caller cannot show it knows.
 */
final readonly class IdTokenVerifier
{
    public const CLOCK_SKEW_SECONDS = 60;

    public function __construct(
        private JsonWebKeySet $keys,
        private Clock $clock,
    ) {}

    /**
     * @throws InvalidIdToken
     * @throws OAuthProviderUnavailable
     */
    public function verify(OAuthProvider $provider, string $jwt, ?string $nonce): VerifiedIdToken
    {
        $settings = ProviderSettings::for($provider);

        if (! $settings->isConfigured()) {
            throw new OAuthProviderUnavailable($provider->value.' sign-in is not configured.');
        }

        $segments = explode('.', $jwt);

        if (count($segments) !== 3) {
            throw new InvalidIdToken('Not a three-segment JWT.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $segments;

        $header = $this->decodeJson($encodedHeader);
        $claims = $this->decodeJson($encodedPayload);
        $signature = Base64Url::decode($encodedSignature);

        if (($header['alg'] ?? null) !== 'RS256') {
            throw new InvalidIdToken('Unsupported alg.');
        }

        $kid = $header['kid'] ?? null;

        if (! is_string($kid) || $kid === '' || $signature === '') {
            throw new InvalidIdToken('Missing kid or signature.');
        }

        $publicKey = $this->keys->publicKey($settings, $kid);

        if ($publicKey === null) {
            throw new InvalidIdToken('Unknown kid.');
        }

        $verified = openssl_verify($encodedHeader.'.'.$encodedPayload, $signature, $publicKey, OPENSSL_ALGO_SHA256);

        if ($verified !== 1) {
            throw new InvalidIdToken('Bad signature.');
        }

        $this->checkIssuer($claims, $settings);
        $this->checkAudience($claims, $settings);
        $this->checkLifetime($claims);
        $this->checkNonce($claims, $settings, $nonce);

        $subject = $claims['sub'] ?? null;

        if (! is_string($subject) || $subject === '' || strlen($subject) > 255) {
            throw new InvalidIdToken('Missing sub.');
        }

        $email = $claims['email'] ?? null;
        $email = is_string($email) && trim($email) !== '' ? strtolower(trim($email)) : null;

        return new VerifiedIdToken(
            $provider,
            $subject,
            $email,
            // Apple sends "true"/"false" strings in some token versions and booleans in others;
            // Google sends a boolean. Anything else - absent, null, "yes" - is NOT verified.
            $email !== null && $this->isTrue($claims['email_verified'] ?? null),
            $this->optionalString($claims['name'] ?? null),
            $this->optionalString($claims['given_name'] ?? null),
            $this->optionalString($claims['family_name'] ?? null),
        );
    }

    /** @param  array<string, mixed>  $claims */
    private function checkIssuer(array $claims, ProviderSettings $settings): void
    {
        $issuer = $claims['iss'] ?? null;

        if (! is_string($issuer) || ! in_array($issuer, $settings->issuers, true)) {
            throw new InvalidIdToken('Wrong iss.');
        }
    }

    /** @param  array<string, mixed>  $claims */
    private function checkAudience(array $claims, ProviderSettings $settings): void
    {
        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];

        foreach ($audiences as $candidate) {
            if (is_string($candidate) && in_array($candidate, $settings->audiences, true)) {
                return;
            }
        }

        throw new InvalidIdToken('Wrong aud.');
    }

    /** @param  array<string, mixed>  $claims */
    private function checkLifetime(array $claims): void
    {
        $now = $this->clock->now()->getTimestamp();
        $expiresAt = $claims['exp'] ?? null;
        $issuedAt = $claims['iat'] ?? null;

        if (! is_int($expiresAt) || $expiresAt + self::CLOCK_SKEW_SECONDS <= $now) {
            throw new InvalidIdToken('Expired or missing exp.');
        }

        if (! is_int($issuedAt) || $issuedAt - self::CLOCK_SKEW_SECONDS > $now) {
            throw new InvalidIdToken('iat in the future or missing.');
        }
    }

    /** @param  array<string, mixed>  $claims */
    private function checkNonce(array $claims, ProviderSettings $settings, ?string $nonce): void
    {
        $claim = $claims['nonce'] ?? null;
        $nonce = $nonce === '' ? null : $nonce;

        if ($nonce === null) {
            if ($settings->nonceRequired || $claim !== null) {
                throw new InvalidIdToken('Nonce required.');
            }

            return;
        }

        if (! is_string($claim) || $claim === '') {
            throw new InvalidIdToken('Token carries no nonce.');
        }

        $hashed = hash('sha256', $nonce);

        $matches = $settings->nonceHashed
            ? hash_equals($claim, $hashed)
            : hash_equals($claim, $nonce) || hash_equals($claim, $hashed);

        if (! $matches) {
            throw new InvalidIdToken('Nonce mismatch.');
        }
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $segment): array
    {
        $json = Base64Url::decode($segment);

        try {
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidIdToken('Segment is not JSON.');
        }

        if (! is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw new InvalidIdToken('Segment is not a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function isTrue(mixed $value): bool
    {
        return $value === true || $value === 'true';
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
