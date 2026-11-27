<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use App\Domain\Shared\Clock;
use RuntimeException;

/**
 * The `client_secret` Apple's /auth/token and /auth/revoke endpoints require: a short-lived
 * JWT signed ES256 with the team's Sign in with Apple private key (.p8), built with openssl
 * so no JWT package is needed.
 *
 *   header  {alg: ES256, kid: <Key ID>}
 *   payload {iss: <Team ID>, iat, exp, aud: https://appleid.apple.com, sub: <client_id>}
 *
 * Apple accepts a lifetime of up to six months; this mints a fresh one per call with five
 * minutes, so a leaked secret is worth nothing and there is no cache to invalidate.
 *
 * openssl_sign() produces a DER-encoded ECDSA signature (SEQUENCE { INTEGER r, INTEGER s });
 * JWS wants the raw 64-byte r||s, so `derToRaw` converts it.
 */
final readonly class AppleClientSecret
{
    private const AUDIENCE = 'https://appleid.apple.com';

    private const LIFETIME_SECONDS = 300;

    public function __construct(private Clock $clock) {}

    public function for(AppleCredentials $credentials): string
    {
        $key = openssl_pkey_get_private($credentials->privateKey);

        if ($key === false) {
            throw new RuntimeException('The Apple private key could not be read.');
        }

        $now = $this->clock->now()->getTimestamp();

        $signingInput = Base64Url::encode(self::json(['alg' => 'ES256', 'kid' => $credentials->keyId]))
            .'.'.Base64Url::encode(self::json([
                'iss' => $credentials->teamId,
                'iat' => $now,
                'exp' => $now + self::LIFETIME_SECONDS,
                'aud' => self::AUDIENCE,
                'sub' => $credentials->clientId,
            ]));

        $der = '';

        if (! openssl_sign($signingInput, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The Apple client secret could not be signed.');
        }

        return $signingInput.'.'.Base64Url::encode(self::derToRaw($der));
    }

    /** DER ECDSA signature -> the 64-byte r||s JWS ES256 uses. */
    public static function derToRaw(string $der): string
    {
        $offset = 0;

        if (ord($der[$offset++] ?? "\0") !== 0x30) {
            throw new RuntimeException('Not a DER ECDSA signature.');
        }

        // SEQUENCE length: short form only (an ES256 signature is at most 72 bytes).
        $offset++;

        $raw = '';

        foreach (['r', 's'] as $_) {
            if (ord($der[$offset++] ?? "\0") !== 0x02) {
                throw new RuntimeException('Not a DER ECDSA signature.');
            }

            $length = ord($der[$offset++] ?? "\0");
            $integer = ltrim(substr($der, $offset, $length), "\0");
            $offset += $length;

            if (strlen($integer) > 32) {
                throw new RuntimeException('Not a P-256 signature.');
            }

            $raw .= str_pad($integer, 32, "\0", STR_PAD_LEFT);
        }

        return $raw;
    }

    /** @param array<string, int|string> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
