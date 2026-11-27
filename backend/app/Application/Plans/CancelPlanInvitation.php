<?php

declare(strict_types=1);

namespace App\Application\Plans;

use App\Domain\Plans\ActivityType;
use App\Domain\Plans\Capability;
use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use App\Domain\Plans\PlanPermissions;
use App\Domain\Plans\PlanStatus;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class CancelPlanInvitation
{
    public function __construct(
        private PlanRepository $plans,
        private PlanInvitationRepository $invitations,
        private RecordActivity $activity,
    ) {}

    /**
     * invited -> removed, in RevokeInvite's order: 404 for a Plan the actor cannot see, 403
     * without InviteMembers, 409 on an archived Plan, then 404 (InvitationNotFound) when the
     * person has no pending invitation here - never asked, already answered, already
     * cancelled, or a malformed id.
     *
     * `removed` rather than `left`: `left` is what DeclinePlanInvitation writes for the
     * invitee's own "no", and `removed` is the organiser-side ending, as RemoveMember writes for
     * an active member. Neither grants access, and AddPlanMembers reuses both, so the person
     * can be asked again. The row is updated, not deleted, because it may be a former member's
     * reused row whose history must survive.
     *
     * @throws PlanNotVisible
     * @throws AuthorizationException
     * @throws PlanNotEditable
     * @throws InvitationNotFound
     */
    public function execute(User $actor, string $planId, string $userId): void
    {
        $context = $this->plans->findVisibleTo($planId, $actor->id);

        if (! PlanPermissions::allows($context->role, Capability::InviteMembers)) {
            throw new AuthorizationException;
        }

        if ($context->plan->status !== PlanStatus::Active->value) {
            throw new PlanNotEditable;
        }

        DB::transaction(function () use ($actor, $context, $userId): void {
            $member = $this->invitations->findInvitation($context->plan->id, $userId, forUpdate: true);

            $member->status = MemberStatus::Removed->value;
            $member->role = MemberRole::Member->value;
            $member->save();

            $this->activity->execute(
                $context->plan->id,
                $actor->id,
                ActivityType::InvitationCancelled,
                RecordActivity::SUBJECT_USER,
                $member->user_id,
                [],
            );
        });
    }
}
