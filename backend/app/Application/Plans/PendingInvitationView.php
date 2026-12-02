<?php

declare(strict_types=1);

namespace App\Application\Plans;

use DateTimeImmutable;

/**
 * One pending direct invitation as the Plan's organisers see it (GET /plans/{plan}/invitations):
 * who was asked and when. The person's display name only - never an email - which is what the
 * organiser already saw when picking them from their People.
 */
final readonly class PendingInvitationView
{
    public function __construct(
        public string $userId,
        public string $displayName,
        public DateTimeImmutable $invitedAt,
        /** Where the user's profile photo can be loaded from; null when they have none. */
        public ?string $avatarUrl = null,
    ) {}
}
