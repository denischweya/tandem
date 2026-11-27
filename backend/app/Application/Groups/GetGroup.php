<?php

declare(strict_types=1);

namespace App\Application\Groups;

final readonly class GetGroup
{
    public function __construct(private GroupRepository $groups) {}

    /** @throws GroupNotFound */
    public function execute(string $ownerId, string $groupId): GroupView
    {
        return $this->groups->viewOf($this->groups->findOwnedBy($groupId, $ownerId));
    }
}
