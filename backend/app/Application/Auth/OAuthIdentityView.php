<?php

declare(strict_types=1);

namespace App\Application\Auth;

use App\Domain\Auth\OAuthProvider;
use DateTimeImmutable;

final readonly class OAuthIdentityView
{
    public function __construct(
        public OAuthProvider $provider,
        public ?string $email,
        public DateTimeImmutable $linkedAt,
        public bool $canUnlink,
    ) {}
}
