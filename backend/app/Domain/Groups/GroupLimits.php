<?php

declare(strict_types=1);

namespace App\Domain\Groups;

/**
 * The size limits on a Group (ADR 0007: "a named, reusable set of people a user plans with").
 *
 * A Group is private to its owner and is filled only from the owner's People - the users they
 * already share an active Plan with - so these limits are not an abuse brake on strangers, which
 * the People check already is. They bound the work one request can do and the size of the
 * response every list renders: a Group is "The Boys (4)" or "Football (10)", not a mailing list.
 */
final class GroupLimits
{
    public const MAX_GROUPS_PER_OWNER = 50;

    public const MAX_MEMBERS_PER_GROUP = 50;

    public const MAX_NAME_LENGTH = 80;

    /** True when a Group holding $current members can take $adding more without passing the cap. */
    public static function canAddMembers(int $current, int $adding): bool
    {
        return $adding >= 0 && $current + $adding <= self::MAX_MEMBERS_PER_GROUP;
    }

    /** True when an owner who already has $owned Groups may create one more. */
    public static function canCreateGroup(int $owned): bool
    {
        return $owned < self::MAX_GROUPS_PER_OWNER;
    }
}
