<?php

declare(strict_types=1);

namespace App\Application\People;

use DateTimeImmutable;

/**
 * One row of GET /people: someone the viewer shares at least one Plan with, both of them as
 * `active` members. Five scalars and nothing else - never the email (blueprint §126), never
 * which Plans they share (the viewer can read those off GET /plans), never anything from the
 * person's profile beyond the display name every co-member already sees in a member list.
 *
 * lastPlannedAt is the created_at of the most recent Plan the two share, which is also the
 * leading key of the list's keyset cursor.
 */
final readonly class PersonView
{
    public function __construct(
        public string $userId,
        public string $displayName,
        public int $sharedPlanCount,
        public DateTimeImmutable $lastPlannedAt,
        /** Where the user's profile photo can be loaded from; null when they have none. */
        public ?string $avatarUrl = null,
    ) {}
}
