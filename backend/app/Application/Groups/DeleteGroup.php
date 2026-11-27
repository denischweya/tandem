<?php

declare(strict_types=1);

namespace App\Application\Groups;

final readonly class DeleteGroup
{
    public function __construct(private GroupRepository $groups) {}

    /**
     * A hard delete. group_members CASCADEs, and plans.group_id is SET NULL (ADR 0007), so no
     * Plan and no plan membership is touched: people already added to a Plan from this Group
     * stay where they are.
     *
     * @throws GroupNotFound
     */
    public function execute(string $ownerId, string $groupId): void
    {
        $this->groups->findOwnedBy($groupId, $ownerId)->delete();
    }
}
