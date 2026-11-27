<?php

declare(strict_types=1);

use App\Domain\Shared\Clock;
use App\Infrastructure\Auth\OAuth\AppleClientSecret;
use App\Infrastructure\Auth\OAuth\AppleCredentials;
use App\Infrastructure\Auth\OAuth\Base64Url;

/** Raw r||s back to DER, the inverse of derToRaw, so openssl_verify can check the JWS. */
function rawToDer(string $raw): string
{
    $integer = function (string $bytes): string {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0".$bytes;
        }

        return "\x02".chr(strlen($bytes)).$bytes;
    };

    $body = $integer(substr($raw, 0, 32)).$integer(substr($raw, 32, 32));

    return "\x30".chr(strlen($body)).$body;
}

it('signs an ES256 client secret that verifies against the key', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    expect($key)->not->toBeFalse();
    if ($key === false) {
        return;
    }

    $pem = '';
    openssl_pkey_export($key, $pem);
    $details = openssl_pkey_get_details($key);
    $publicPem = is_array($details) && is_string($details['key'] ?? null) ? $details['key'] : '';

    $clock = new class implements Clock
    {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2026-11-27T12:00:00Z');
        }
    };

    $jwt = (new AppleClientSecret($clock))->for(new AppleCredentials(
        'TEAM', 'KID', $pem, 'app.tandem.mobile', 'https://t', 'https://r',
    ));

    [$header, $payload, $signature] = explode('.', $jwt);
    $raw = Base64Url::decode($signature);

    expect(strlen($raw))->toBe(64)
        ->and(openssl_verify("{$header}.{$payload}", rawToDer($raw), $publicPem, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(json_decode(Base64Url::decode($payload), true))->toBe([
            'iss' => 'TEAM',
            'iat' => 1795780800,
            'exp' => 1795781100,
            'aud' => 'https://appleid.apple.com',
            'sub' => 'app.tandem.mobile',
        ]);
});

it('pads short integers when converting DER to raw', function (): void {
    $der = "\x30\x08\x02\x02\x00\x81\x02\x02\x01\x02";

    expect(bin2hex(AppleClientSecret::derToRaw($der)))
        ->toBe(str_repeat('00', 31).'81'.str_repeat('00', 30).'0102');
});
