<?php

declare(strict_types=1);

namespace App\Application\Plans;

use App\Domain\Plans\ActivityType;
use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use Illuminate\Support\Facades\DB;

final readonly class DeclinePlanInvitation
{
    public function __construct(
        private PlanInvitationRepository $members,
        private RecordActivity $activity,
    ) {}

    /**
     * invited -> left. `left` rather than deleting the row: the row may be a former member's
     * reused one (AddPlanMembers reuses left/removed rows), and deleting it would erase that
     * history; MemberStatus has no `declined` case, and `left` already means "chose not to be
     * in this Plan" to every reader of the table. Allowed on an archived Plan too - saying no
     * is never refused.
     *
     * @throws InvitationNotFound
     */
    public function execute(string $userId, string $planId): void
    {
        DB::transaction(function () use ($userId, $planId): void {
            $member = $this->members->findInvitation($planId, $userId, forUpdate: true);

            $member->status = MemberStatus::Left->value;
            $member->role = MemberRole::Member->value;
            $member->save();

            $this->activity->execute($planId, $userId, ActivityType::MemberDeclined, RecordActivity::SUBJECT_USER, $userId, []);
        });
    }
}
