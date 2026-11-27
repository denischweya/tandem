<?php

declare(strict_types=1);

namespace App\Application\Groups;

use DateTimeImmutable;

/**
 * A Group as its owner sees it. Only ever built for the owner - nothing in the API shows a Group
 * to anyone else, including the people in it.
 *
 * $members is the whole membership, ordered by when each person was added (oldest first): a
 * Group is capped at GroupLimits::MAX_MEMBERS_PER_GROUP, so there is no member pagination to
 * design. memberCount is count($members), carried separately so the resource can publish it
 * without a computation the document generator cannot type.
 */
final readonly class GroupView
{
    /** @param list<GroupMemberView> $members */
    public function __construct(
        public string $id,
        public string $name,
        public int $memberCount,
        public array $members,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
