<?php

declare(strict_types=1);

namespace App\Application\Groups;

use App\Application\Plans\CursorPage;
use App\Application\Plans\PageQuery;

final readonly class ListGroups
{
    public function __construct(private GroupRepository $groups) {}

    /**
     * The owner's Groups only. A Group someone else created with the actor in it is not listed:
     * Groups are the owner's private address book, not shared spaces.
     *
     * @return CursorPage<GroupView>
     */
    public function execute(string $ownerId, PageQuery $query): CursorPage
    {
        return $this->groups->listOwnedBy($ownerId, $query);
    }
}
