<?php

declare(strict_types=1);

namespace App\Application\Plans;

use App\Models\PlanMember;

/**
 * The invitee's view of the `invited` plan_members rows POST /plans/{plan}/members writes.
 * Separate from PlanMemberRepository because every method there runs after findVisibleTo(),
 * and nothing here can: the actor is by definition not an active member yet. The row's
 * existence is the authority, as the token is for AcceptInvite.
 */
interface PlanInvitationRepository
{
    /**
     * The actor's own `invited` row on $planId. $forUpdate takes a row lock for the accept and
     * decline writes.
     *
     * @throws InvitationNotFound for a malformed or non-canonical id, no row, or a row in any
     *                            status but `invited`
     */
    public function findInvitation(string $planId, string $userId, bool $forUpdate = false): PlanMember;

    /**
     * The actor's `invited` rows on ACTIVE Plans, ordered by when they were asked
     * (plan_members.updated_at DESC, id DESC).
     *
     * @return CursorPage<PlanInvitationView>
     */
    public function listInvitationsFor(string $userId, PageQuery $query): CursorPage;
}
