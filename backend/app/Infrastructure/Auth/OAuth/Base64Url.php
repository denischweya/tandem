<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

final class Base64Url
{
    /** Strict: returns '' for anything that is not base64url, so callers treat it as invalid. */
    public static function decode(string $value): string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return '';
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    public static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
