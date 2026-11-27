<?php

declare(strict_types=1);

namespace App\Application\Plans;

use App\Domain\Plans\Capability;
use App\Domain\Plans\PlanPermissions;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class ListPendingInvitations
{
    public function __construct(
        private PlanRepository $plans,
        private PlanInvitationRepository $invitations,
    ) {}

    /**
     * The Plan's pending direct invitations, newest first. ListPlanInvites' rules: 404 for a
     * Plan the actor cannot see, 403 without InviteMembers - the people who may ask someone
     * are the people who may see who has been asked - and no status check, because reading is
     * not writing (an archived Plan's list is still readable).
     *
     * @return CursorPage<PendingInvitationView>
     *
     * @throws PlanNotVisible
     * @throws AuthorizationException
     */
    public function execute(User $actor, string $planId, PageQuery $query): CursorPage
    {
        $context = $this->plans->findVisibleTo($planId, $actor->id);

        if (! PlanPermissions::allows($context->role, Capability::InviteMembers)) {
            throw new AuthorizationException;
        }

        return $this->invitations->listPendingForPlan($context->plan->id, $query);
    }
}
