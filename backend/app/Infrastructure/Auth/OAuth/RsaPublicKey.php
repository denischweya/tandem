<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use InvalidArgumentException;

/**
 * Turns an RSA JSON Web Key's modulus and exponent into a PEM public key openssl can verify
 * with - so ID tokens are checked with ext-openssl alone, and no JWT package is needed.
 *
 * The PEM is a DER SubjectPublicKeyInfo (RFC 5280 §4.1):
 *
 *   SEQUENCE {
 *     SEQUENCE { OID 1.2.840.113549.1.1.1 (rsaEncryption), NULL }
 *     BIT STRING { SEQUENCE { INTEGER n, INTEGER e } }   -- RSAPublicKey, RFC 8017 §A.1.1
 *   }
 */
final class RsaPublicKey
{
    /** DER of AlgorithmIdentifier { rsaEncryption, NULL }. */
    private const RSA_ALGORITHM_IDENTIFIER = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";

    public static function pemFromJwk(string $modulus, string $exponent): string
    {
        $n = Base64Url::decode($modulus);
        $e = Base64Url::decode($exponent);

        if ($n === '' || $e === '') {
            throw new InvalidArgumentException('An RSA JWK needs both n and e.');
        }

        $rsaPublicKey = self::sequence(self::integer($n).self::integer($e));

        // The leading 0x00 is the BIT STRING's unused-bits count.
        $spki = self::sequence(self::RSA_ALGORITHM_IDENTIFIER.self::element("\x03", "\x00".$rsaPublicKey));

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($spki), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");

        // DER INTEGERs are two's complement: a high bit set would read as negative, so an
        // unsigned big-endian value needs a leading zero byte whenever its first bit is 1.
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00".$bytes;
        }

        return self::element("\x02", $bytes);
    }

    private static function sequence(string $contents): string
    {
        return self::element("\x30", $contents);
    }

    private static function element(string $tag, string $contents): string
    {
        return $tag.self::length(strlen($contents)).$contents;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)).$bytes;
    }
}
