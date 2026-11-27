<?php

declare(strict_types=1);

namespace App\Application\Groups;

final readonly class UpdateGroup
{
    public function __construct(private GroupRepository $groups) {}

    /** Renames the Group. Its members are changed through the member routes, not here. */
    public function execute(string $ownerId, string $groupId, string $name): GroupView
    {
        $group = $this->groups->findOwnedBy($groupId, $ownerId);

        $group->name = $name;
        $group->save();

        return $this->groups->viewOf($group);
    }
}
