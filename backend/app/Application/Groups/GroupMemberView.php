<?php

declare(strict_types=1);

namespace App\Application\Groups;

use DateTimeImmutable;

/** One member of a Group, as its owner sees it: the user id, display name and when they were added. */
final readonly class GroupMemberView
{
    public function __construct(
        public string $userId,
        public string $displayName,
        public DateTimeImmutable $addedAt,
        /** Where the user's profile photo can be loaded from; null when they have none. */
        public ?string $avatarUrl = null,
    ) {}
}
