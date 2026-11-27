<?php

declare(strict_types=1);

use App\Infrastructure\Auth\OAuth\Base64Url;
use App\Infrastructure\Auth\OAuth\RsaPublicKey;

// Plain PHPUnit: the JWK -> PEM conversion is pure byte work, checked against openssl itself.

it('builds the same public key openssl derives from the private key', function (int $bits): void {
    $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

    if ($key === false) {
        throw new RuntimeException('openssl_pkey_new failed.');
    }

    $details = openssl_pkey_get_details($key);

    if ($details === false) {
        throw new RuntimeException('openssl_pkey_get_details failed.');
    }
    $pem = RsaPublicKey::pemFromJwk(Base64Url::encode($details['rsa']['n']), Base64Url::encode($details['rsa']['e']));

    expect($pem)->toBe($details['key']);

    // And it verifies a signature made with the private half.
    openssl_sign('payload', $signature, $key, OPENSSL_ALGO_SHA256);
    expect(openssl_verify('payload', $signature, $pem, OPENSSL_ALGO_SHA256))->toBe(1);
})->with([1024, 2048]);

it('refuses a JWK with a missing or malformed component', function (string $n, string $e): void {
    RsaPublicKey::pemFromJwk($n, $e);
})->with([
    'empty n' => ['', 'AQAB'],
    'empty e' => ['AQAB', ''],
    'not base64url' => ['a+b/c=', 'AQAB'],
])->throws(InvalidArgumentException::class);
