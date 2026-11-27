<?php

declare(strict_types=1);

namespace App\Application\Plans;

use App\Domain\Plans\ActivityType;
use App\Domain\Plans\MemberStatus;
use App\Domain\Plans\PlanStatus;
use App\Domain\Shared\Clock;
use App\Models\Plan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class AcceptPlanInvitation
{
    public function __construct(
        private PlanInvitationRepository $members,
        private PlanRepository $plans,
        private RecordActivity $activity,
        private Clock $clock,
    ) {}

    /**
     * invited -> active, with joined_at from the Clock and a member.joined row: from here on the
     * person is indistinguishable from one who joined through an invite link (AcceptInvite steps
     * 7 and 8). The row is locked, so a double-tapped accept writes one member.joined, and the
     * second request finds no `invited` row and answers the same 404 as any other.
     *
     * Like AcceptInvite, findVisibleTo() runs once, after the commit, to build the response - it
     * cannot throw unless the write above was dropped.
     *
     * @throws InvitationNotFound
     */
    public function execute(string $userId, string $planId): PlanContext
    {
        DB::transaction(function () use ($userId, $planId): void {
            $member = $this->members->findInvitation($planId, $userId, forUpdate: true);

            $plan = Plan::query()->find($member->plan_id);

            // An archived Plan's invitation is as dead as an archived Plan's invite link
            // (AcceptInvite answers InviteNotUsable there, not PlanNotEditable).
            if ($plan === null || $plan->status !== PlanStatus::Active->value) {
                throw new InvitationNotFound;
            }

            $member->status = MemberStatus::Active->value;
            $member->joined_at = Carbon::instance($this->clock->now());
            $member->save();

            $this->activity->execute($planId, $userId, ActivityType::MemberJoined, RecordActivity::SUBJECT_USER, $userId, []);
        });

        return $this->plans->findVisibleTo($planId, $userId);
    }
}
