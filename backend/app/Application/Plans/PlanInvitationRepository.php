<?php

declare(strict_types=1);

namespace App\Application\Plans;

use App\Models\PlanMember;

/**
 * The `invited` plan_members rows POST /plans/{plan}/members writes, from both sides: the
 * invitee's (findInvitation, listInvitationsFor - which cannot run after findVisibleTo(),
 * because the invitee is by definition not an active member yet; the row's existence is the
 * authority, as the token is for AcceptInvite) and the organisers' (listPendingForPlan, called
 * only after the use case has checked the actor's role). Separate from PlanMemberRepository,
 * which lists active members only.
 */
interface PlanInvitationRepository
{
    /**
     * The actor's own `invited` row on $planId. $forUpdate takes a row lock for the accept and
     * decline writes.
     *
     * @throws InvitationNotFound for a malformed or non-canonical (uppercase) id, no row, or a
     *                            row in any status but `invited`
     */
    public function findInvitation(string $planId, string $userId, bool $forUpdate = false): PlanMember;

    /**
     * The actor's `invited` rows on ACTIVE Plans, ordered by when they were asked
     * (plan_members.updated_at DESC, id DESC).
     *
     * @return CursorPage<PlanInvitationView>
     */
    public function listInvitationsFor(string $userId, PageQuery $query): CursorPage;

    /**
     * Every `invited` row on $planId, newest first (plan_members.updated_at DESC, id DESC), with
     * the invitee's display name. Soft-deleted accounts are left out.
     *
     * @return CursorPage<PendingInvitationView>
     */
    public function listPendingForPlan(string $planId, PageQuery $query): CursorPage;
}
