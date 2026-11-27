<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A provider's signing keys, fetched from its JWKS endpoint and held in the cache store.
 *
 * Cached for the max-age the provider sends (Google sends one; Apple does not), clamped to
 * [5 minutes, 24 hours] and defaulting to an hour. Both providers rotate keys with overlap, so
 * a token signed by a key newer than the cached set is the one case worth a refetch: an
 * unknown `kid` triggers one, at most once per REFETCH_COOLDOWN_SECONDS per provider, so a
 * stream of tokens naming made-up key ids cannot turn this API into a request amplifier
 * against Google or Apple.
 */
final class JsonWebKeySet
{
    private const DEFAULT_TTL_SECONDS = 3600;

    private const MIN_TTL_SECONDS = 300;

    private const MAX_TTL_SECONDS = 86400;

    private const REFETCH_COOLDOWN_SECONDS = 300;

    /**
     * The PEM public key for `kid`, or null when the provider publishes no RSA key by that id.
     *
     * @throws OAuthProviderUnavailable when the key set cannot be fetched at all
     */
    public function publicKey(ProviderSettings $settings, string $kid): ?string
    {
        $cacheKey = $this->cacheKey($settings);

        /** @var array<string, string>|null $keys */
        $keys = Cache::get($cacheKey);

        if (! is_array($keys)) {
            $keys = $this->fetch($settings);
        } elseif (! array_key_exists($kid, $keys) && Cache::add($cacheKey.':refetched', true, self::REFETCH_COOLDOWN_SECONDS)) {
            $keys = $this->fetch($settings);
        }

        return $keys[$kid] ?? null;
    }

    /** @return array<string, string> kid => PEM */
    private function fetch(ProviderSettings $settings): array
    {
        try {
            $response = Http::timeout(5)->connectTimeout(3)->acceptJson()->get($settings->jwksUri)->throw();
        } catch (ConnectionException|RequestException $e) {
            Log::warning('oauth.jwks_fetch_failed', [
                'event' => 'oauth.jwks_fetch_failed',
                'provider' => $settings->provider->value,
                'error' => $e->getMessage(),
            ]);

            throw new OAuthProviderUnavailable('Could not fetch the '.$settings->provider->value.' signing keys.', 0, $e);
        }

        $keys = [];
        $published = $response->json('keys');

        foreach (is_array($published) ? $published : [] as $jwk) {
            if (! is_array($jwk)) {
                continue;
            }

            $kid = $jwk['kid'] ?? null;
            $n = $jwk['n'] ?? null;
            $e = $jwk['e'] ?? null;

            // Only RSA signing keys: RS256 is the only algorithm IdTokenVerifier accepts, and a
            // key marked for encryption must never verify a signature.
            if (($jwk['kty'] ?? null) !== 'RSA' || ! is_string($kid) || ! is_string($n) || ! is_string($e)) {
                continue;
            }

            if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
                continue;
            }

            if (Base64Url::decode($n) === '' || Base64Url::decode($e) === '') {
                continue;
            }

            $keys[$kid] = RsaPublicKey::pemFromJwk($n, $e);
        }

        if ($keys === []) {
            throw new OAuthProviderUnavailable('The '.$settings->provider->value.' key set has no usable RSA keys.');
        }

        Cache::put($this->cacheKey($settings), $keys, $this->ttl($response->header('Cache-Control')));

        return $keys;
    }

    private function ttl(string $cacheControl): int
    {
        if (preg_match('/max-age=(\d+)/i', $cacheControl, $match) !== 1) {
            return self::DEFAULT_TTL_SECONDS;
        }

        return max(self::MIN_TTL_SECONDS, min(self::MAX_TTL_SECONDS, (int) $match[1]));
    }

    private function cacheKey(ProviderSettings $settings): string
    {
        // The URI is part of the key so a config change to a different endpoint never serves
        // keys cached from the old one.
        return 'oauth:jwks:'.$settings->provider->value.':'.hash('sha256', $settings->jwksUri);
    }
}
