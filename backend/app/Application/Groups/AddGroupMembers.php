<?php

declare(strict_types=1);

namespace App\Application\Groups;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class AddGroupMembers
{
    public function __construct(
        private GroupRepository $groups,
        private MembershipWriter $members,
    ) {}

    /**
     * The Group row is locked for the duration, so two concurrent adds cannot both pass the size
     * cap. findOwnedBy() runs first, so a non-owner gets the Group 404 before any People check
     * could tell them anything.
     *
     * @param  list<string>  $userIds
     *
     * @throws GroupNotFound
     * @throws ValidationException
     */
    public function execute(string $ownerId, string $groupId, array $userIds): GroupView
    {
        $group = DB::transaction(function () use ($ownerId, $groupId, $userIds) {
            $group = $this->groups->findOwnedBy($groupId, $ownerId, forUpdate: true);

            if ($this->members->add($group, $userIds) > 0) {
                $group->touch();
            }

            return $group;
        });

        return $this->groups->viewOf($group);
    }
}
