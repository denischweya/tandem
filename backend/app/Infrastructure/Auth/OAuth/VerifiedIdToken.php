<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use App\Domain\Auth\OAuthProvider;

/**
 * The claims of an ID token whose signature, issuer, audience, lifetime and nonce have all
 * been checked. Nothing else in the API ever sees an unverified claim.
 */
final readonly class VerifiedIdToken
{
    public function __construct(
        public OAuthProvider $provider,
        public string $subject,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name,
        public ?string $givenName,
        public ?string $familyName,
    ) {}
}
