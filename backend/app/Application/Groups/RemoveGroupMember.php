<?php

declare(strict_types=1);

namespace App\Application\Groups;

use App\Models\GroupMember;
use Illuminate\Support\Str;

final readonly class RemoveGroupMember
{
    public function __construct(private GroupRepository $groups) {}

    /**
     * Removes one person from the owner's Group. Nothing else changes: the person is not told,
     * and any Plan they were added to from this Group keeps them.
     *
     * @throws GroupNotFound
     * @throws GroupMemberNotFound
     */
    public function execute(string $ownerId, string $groupId, string $userId): void
    {
        $group = $this->groups->findOwnedBy($groupId, $ownerId);

        // The shape check keeps an attacker-chosen path segment away from a uuid column, where
        // it would be Postgres 22P02 and a 500.
        $deleted = Str::isUuid($userId)
            ? GroupMember::query()->where('group_id', $group->id)->where('user_id', strtolower($userId))->delete()
            : 0;

        if ($deleted === 0) {
            throw new GroupMemberNotFound;
        }

        $group->touch();
    }
}
