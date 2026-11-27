<?php

declare(strict_types=1);

namespace App\Application\Auth;

use App\Domain\Shared\TimeZoneId;

/**
 * What the client may add to an OAuth sign-in that the ID token cannot carry: Apple's name,
 * which Apple hands the app ONLY on the first authorization and never puts in the token, and
 * the device's time zone and locale for a newly created profile. Used only when an account is
 * created; ignored for a returning or linked user, whose profile already exists.
 */
final readonly class OAuthProfileHints
{
    public function __construct(
        public ?string $givenName = null,
        public ?string $familyName = null,
        public ?TimeZoneId $timezone = null,
        public ?string $locale = null,
    ) {}
}
