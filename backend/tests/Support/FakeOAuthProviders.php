<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Infrastructure\Auth\OAuth\Base64Url;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Stands in for Google and Apple in the OAuth suites, with no network: a locally generated RSA
 * key pair whose public half is served as each provider's JWKS through Http::fake(), and a
 * signer that mints ID tokens with it. Every claim the verifier checks can be overridden, so a
 * test refuses exactly one thing at a time.
 *
 * The key pairs are generated once per process (RSA generation is the slow part) and shared by
 * every test; nothing about them is test-specific.
 */
final class FakeOAuthProviders
{
    public const GOOGLE_JWKS_URI = 'https://google.test/oauth2/v3/certs';

    public const APPLE_JWKS_URI = 'https://apple.test/auth/keys';

    public const GOOGLE_IOS_CLIENT_ID = 'ios-client.apps.googleusercontent.com';

    public const GOOGLE_WEB_CLIENT_ID = 'web-client.apps.googleusercontent.com';

    public const APPLE_BUNDLE_ID = 'app.tandem.mobile';

    public const KID = 'test-key-1';

    /** A claim value that removes the claim from the token entirely. */
    public const ABSENT = '__absent__';

    private static ?OpenSSLAsymmetricKey $key = null;

    private static ?OpenSSLAsymmetricKey $otherKey = null;

    /**
     * Configures both providers and fakes both JWKS endpoints. Any other outbound request
     * fails the test, so nothing here can reach the real Google or Apple.
     */
    public static function install(): void
    {
        config([
            'services.oauth.google.client_ids' => [self::GOOGLE_IOS_CLIENT_ID, self::GOOGLE_WEB_CLIENT_ID],
            'services.oauth.google.jwks_uri' => self::GOOGLE_JWKS_URI,
            'services.oauth.apple.client_ids' => [self::APPLE_BUNDLE_ID],
            'services.oauth.apple.jwks_uri' => self::APPLE_JWKS_URI,
        ]);

        $jwks = Http::response(['keys' => [self::jwk(self::key(), self::KID)]], 200, ['Cache-Control' => 'public, max-age=21600']);

        Http::preventStrayRequests();
        Http::fake([
            self::GOOGLE_JWKS_URI => $jwks,
            self::APPLE_JWKS_URI => $jwks,
        ]);
    }

    /** @param  array<string, mixed>  $claims  merged over a valid Google token's claims */
    public static function googleToken(array $claims = [], ?string $kid = self::KID, ?OpenSSLAsymmetricKey $key = null): string
    {
        return self::sign(array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::GOOGLE_IOS_CLIENT_ID,
            'azp' => self::GOOGLE_IOS_CLIENT_ID,
            'sub' => '110169484474386276334',
            'email' => 'ada@gmail.test',
            'email_verified' => true,
            'name' => 'Ada Lovelace',
            'given_name' => 'Ada',
            'family_name' => 'Lovelace',
            'iat' => time(),
            'exp' => time() + 3600,
        ], $claims), $kid, $key);
    }

    /**
     * An Apple token bound to $rawNonce the way Apple binds one: the claim is the hex SHA-256
     * of the raw value the client keeps.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function appleToken(string $rawNonce, array $claims = []): string
    {
        return self::sign(array_merge([
            'iss' => 'https://appleid.apple.com',
            'aud' => self::APPLE_BUNDLE_ID,
            'sub' => '001234.abcdef0123456789abcdef0123456789.0123',
            'email' => 'x7k2p9qz4m@privaterelay.appleid.com',
            // Apple sends these as strings.
            'email_verified' => 'true',
            'is_private_email' => 'true',
            'nonce' => hash('sha256', $rawNonce),
            'nonce_supported' => true,
            'iat' => time(),
            'exp' => time() + 600,
        ], $claims), self::KID, null);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $header
     */
    public static function sign(array $claims, ?string $kid = self::KID, ?OpenSSLAsymmetricKey $key = null, array $header = []): string
    {
        $header = array_merge(['alg' => 'RS256', 'typ' => 'JWT'], $kid === null ? [] : ['kid' => $kid], $header);
        $claims = array_filter($claims, fn (mixed $value): bool => $value !== self::ABSENT);

        $signingInput = Base64Url::encode((string) json_encode($header)).'.'.Base64Url::encode((string) json_encode($claims));

        if (! openssl_sign($signingInput, $signature, $key ?? self::key(), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('openssl_sign failed.');
        }

        return $signingInput.'.'.Base64Url::encode($signature);
    }

    /** A second key pair no JWKS publishes, for forging a signature under a published kid. */
    public static function otherKey(): OpenSSLAsymmetricKey
    {
        return self::$otherKey ??= self::generate();
    }

    public static function key(): OpenSSLAsymmetricKey
    {
        return self::$key ??= self::generate();
    }

    /** @return array<string, string> */
    public static function jwk(OpenSSLAsymmetricKey $key, string $kid): array
    {
        $details = openssl_pkey_get_details($key);

        if (! is_array($details) || ! isset($details['rsa']['n'], $details['rsa']['e'])) {
            throw new RuntimeException('Not an RSA key.');
        }

        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n' => Base64Url::encode($details['rsa']['n']),
            'e' => Base64Url::encode($details['rsa']['e']),
        ];
    }

    private static function generate(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        if ($key === false) {
            throw new RuntimeException('openssl_pkey_new failed.');
        }

        return $key;
    }
}
