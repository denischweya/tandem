<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

/**
 * What Apple's server-to-server token endpoints need, read from `services.oauth.apple`:
 * the Team ID, the Sign in with Apple key's Key ID and private key (.p8), and the client_id
 * the authorization codes were issued to - the app's bundle ID for native sign-in.
 *
 * `fromConfig()` returns null unless every piece is present, which is what makes the whole
 * authorization-code exchange and revocation path inert until the owner adds credentials.
 */
final readonly class AppleCredentials
{
    public function __construct(
        public string $teamId,
        public string $keyId,
        public string $privateKey,
        public string $clientId,
        public string $tokenUri,
        public string $revokeUri,
    ) {}

    public static function fromConfig(): ?self
    {
        $teamId = self::string(config('services.oauth.apple.team_id'));
        $keyId = self::string(config('services.oauth.apple.key_id'));
        $privateKey = self::privateKey(self::string(config('services.oauth.apple.private_key')));
        $clientId = self::string(config('services.oauth.apple.bundle_id'));

        if ($teamId === '' || $keyId === '' || $privateKey === '' || $clientId === '') {
            return null;
        }

        return new self(
            $teamId,
            $keyId,
            $privateKey,
            $clientId,
            self::string(config('services.oauth.apple.token_uri')) ?: 'https://appleid.apple.com/auth/token',
            self::string(config('services.oauth.apple.revoke_uri')) ?: 'https://appleid.apple.com/auth/revoke',
        );
    }

    /**
     * APPLE_PRIVATE_KEY is either the .p8 file's contents (PEM, possibly with its newlines
     * escaped as `\n` to fit on one env line) or a path to the file.
     */
    private static function privateKey(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '-----BEGIN')) {
            return str_replace('\n', "\n", $value);
        }

        $path = str_starts_with($value, '/') ? $value : base_path($value);

        if (! is_file($path) || ! is_readable($path)) {
            return '';
        }

        $contents = file_get_contents($path);

        return $contents === false ? '' : $contents;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
