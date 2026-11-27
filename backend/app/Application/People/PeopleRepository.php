<?php

declare(strict_types=1);

namespace App\Application\People;

use App\Application\Plans\CursorPage;
use App\Application\Plans\PageQuery;

/**
 * "People" (ADR 0007's People tab): the users a viewer shares at least one Plan with, where
 * BOTH are `active` members of it. That one definition is the whole privacy boundary for the
 * people-and-groups surface - a Group can only hold the owner's People, and an owner or admin
 * can only add their People to a Plan without an invite link - so it lives in exactly one
 * implementation, and every caller asks it rather than restating it.
 *
 * What is deliberately NOT a person: someone with only an `invited`, `left` or `removed` row on
 * a shared Plan (a pending add is not a relationship yet, and a removal ends one), a
 * soft-deleted account, a suspended account, and the viewer themselves. Plans of every status
 * count, archived included: an archived Plan is still something the two did together.
 */
interface PeopleRepository
{
    /**
     * Ordered by lastPlannedAt DESC, user id DESC. $search, when given, is a case-insensitive
     * substring match on display_name, applied INSIDE the viewer's People - it can never reach
     * anyone outside them.
     *
     * @return CursorPage<PersonView>
     */
    public function listFor(string $viewerId, ?string $search, PageQuery $query): CursorPage;

    /**
     * The subset of $userIds that are the viewer's People, in no particular order. A malformed,
     * unknown or non-People id is simply absent from the answer, so a caller comparing counts
     * learns "not all of these" and never which one or why - which is what makes it safe to
     * answer a client-chosen id list at all.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function filterToPeople(string $viewerId, array $userIds): array;

    /**
     * display_name keyed by user id, for ids the caller has already established it may name.
     * An id with no profile is absent.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function displayNames(array $userIds): array;
}
