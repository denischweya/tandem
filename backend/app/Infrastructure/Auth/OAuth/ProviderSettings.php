<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use App\Domain\Auth\OAuthProvider;

/**
 * What an ID token from one provider must satisfy, read from config/services.php's `oauth`
 * block. Built per request rather than cached, so a test can change config between calls.
 */
final readonly class ProviderSettings
{
    /**
     * @param  list<string>  $issuers  accepted `iss` values
     * @param  list<string>  $audiences  accepted `aud` values: every client ID this API serves
     */
    public function __construct(
        public OAuthProvider $provider,
        public array $issuers,
        public array $audiences,
        public string $jwksUri,
        public bool $nonceRequired,
        public bool $nonceHashed,
    ) {}

    public static function for(OAuthProvider $provider): self
    {
        $key = 'services.oauth.'.$provider->value;

        return new self(
            $provider,
            self::strings(config($key.'.issuers')),
            self::strings(config($key.'.client_ids')),
            (string) config($key.'.jwks_uri'),
            (bool) config($key.'.nonce_required', false),
            (bool) config($key.'.nonce_hashed', false),
        );
    }

    public function isConfigured(): bool
    {
        return $this->audiences !== [] && $this->issuers !== [] && $this->jwksUri !== '';
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        $strings = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $strings[] = trim($item);
            }
        }

        return $strings;
    }
}
