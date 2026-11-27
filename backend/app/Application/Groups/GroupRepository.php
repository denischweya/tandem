<?php

declare(strict_types=1);

namespace App\Application\Groups;

use App\Application\Plans\CursorPage;
use App\Application\Plans\PageQuery;
use App\Models\Group;

/**
 * Reads only, like every repository in this codebase: the writes assign field by field inside
 * each use case's own transaction. In Application rather than Domain because it names
 * App\Models\Group (ADR 0001, revision 2026-10-09).
 *
 * Ownership is enforced by the query, not checked afterwards: findOwnedBy() never loads a Group
 * the actor does not own, so there is no code path in which another user's Group is in memory
 * and a forgotten check could leak it.
 */
interface GroupRepository
{
    /**
     * The owner's Group, or GroupNotFound for every other case (see that class). $forUpdate
     * takes a row lock, which the membership writers use to serialise concurrent adds against
     * the size cap.
     *
     * @throws GroupNotFound
     */
    public function findOwnedBy(string $groupId, string $ownerId, bool $forUpdate = false): Group;

    /**
     * The owner's Groups, ordered created_at ASC, id ASC.
     *
     * @return CursorPage<GroupView>
     */
    public function listOwnedBy(string $ownerId, PageQuery $query): CursorPage;

    public function viewOf(Group $group): GroupView;

    public function countOwnedBy(string $ownerId): int;

    /**
     * Every member's user id, including any whose account has since been soft-deleted or
     * suspended - callers that act on the list filter it through PeopleRepository.
     *
     * @return list<string>
     */
    public function memberIds(string $groupId): array;
}
