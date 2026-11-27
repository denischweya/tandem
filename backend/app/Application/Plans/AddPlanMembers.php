<?php

declare(strict_types=1);

namespace App\Application\Plans;

use App\Application\Groups\GroupNotFound;
use App\Application\Groups\GroupRepository;
use App\Application\People\NotYourPeople;
use App\Application\People\PeopleRepository;
use App\Domain\Plans\ActivityType;
use App\Domain\Plans\Capability;
use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use App\Domain\Plans\PlanPermissions;
use App\Domain\Plans\PlanStatus;
use App\Domain\Plans\Visibility;
use App\Models\PlanMember;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adding people to a Plan without an invite link: an owner or admin picks people they already
 * share a Plan with (their People), or one of their Groups, and each person gets an `invited`
 * plan_members row.
 *
 * `invited` and not `active`, and that is the consent rule Wave 2 §10.5 states for refusing
 * member_ids on POST /plans: "adding people by id bypasses the only consented join path there
 * is". MemberStatus::Invited has existed since Wave 0 and PlanPermissions::grantsAccess() already
 * gives it nothing, so a person added here cannot see the Plan, its members, its chat or its
 * feed until they accept (POST /invitations/{plan}/accept), and can decline instead. That is the
 * same consent the link channel records, without a token: the authority to be asked comes from
 * already sharing a Plan with the person asking.
 */
final readonly class AddPlanMembers
{
    public function __construct(
        private PlanRepository $plans,
        private PlanMemberRepository $members,
        private PeopleRepository $people,
        private GroupRepository $groups,
        private RecordActivity $activity,
    ) {}

    /**
     * Refusals in InvitePlanMember's order and with its statuses - 404 for a Plan the actor
     * cannot see, 403 without the invite-members capability, 409 for an archived or private
     * Plan - followed by the 422s that are specific to this route. Every one is thrown before
     * the transaction opens.
     *
     * @param  list<string>  $userIds  lowercased and de-duplicated by the FormRequest
     *
     * @throws PlanNotVisible
     * @throws AuthorizationException
     * @throws PlanNotEditable
     * @throws PlanNotInvitable
     * @throws ValidationException
     */
    public function execute(User $actor, string $planId, array $userIds, ?string $groupId): AddedPlanMembers
    {
        $context = $this->plans->findVisibleTo($planId, $actor->id);

        if (! PlanPermissions::allows($context->role, Capability::InviteMembers)) {
            throw new AuthorizationException;
        }

        // Owner may invite at admin or member, admin at member only; this route always adds at
        // `member`, which both may do - checked anyway so the rule has one source.
        if (! PlanPermissions::canInviteWithRole($context->role, MemberRole::Member)) {
            throw new AuthorizationException;
        }

        if ($context->plan->status !== PlanStatus::Active->value) {
            throw new PlanNotEditable;
        }

        if ($context->plan->visibility === Visibility::Private->value) {
            throw new PlanNotInvitable;
        }

        // Directly named ids are all-or-nothing, for NotYourPeople's reason.
        if ($userIds !== [] && count($this->people->filterToPeople($actor->id, $userIds)) !== count($userIds)) {
            throw NotYourPeople::on('user_ids');
        }

        $fromGroup = [];

        if ($groupId !== null) {
            try {
                $group = $this->groups->findOwnedBy($groupId, $actor->id);
            } catch (GroupNotFound) {
                // A 422 on the field, not the Group 404: the URL names a Plan the actor can see,
                // and answering "not found" for it would read as the Plan having vanished.
                throw ValidationException::withMessages(['group_id' => ['That group does not exist.']]);
            }

            $fromGroup = $this->groups->memberIds($group->id);
        }

        // A Group's members are filtered rather than refused: the owner chose them when each
        // was one of their People, and someone who has since stopped being one (left every
        // shared Plan, deleted their account) is skipped and reported as unchanged.
        $eligibleFromGroup = $fromGroup === [] ? [] : $this->people->filterToPeople($actor->id, $fromGroup);

        $requested = array_values(array_unique([...$userIds, ...$fromGroup]));
        $candidates = array_values(array_unique([...$userIds, ...$eligibleFromGroup]));

        try {
            $invitedIds = $this->write($actor, $planId, $candidates);
        } catch (UniqueConstraintViolationException $e) {
            // Two concurrent adds of the same person can both find no row and both insert; the
            // loser's transaction has rolled back by the time this runs (the catch sits around
            // DB::transaction(), AcceptInvite's measured placement). One retry re-reads the rows
            // the winner wrote and treats those people as unchanged.
            if ($e->columns !== ['plan_id', 'user_id']) {
                throw $e;
            }

            $invitedIds = $this->write($actor, $planId, $candidates);
        }

        $names = $this->people->displayNames($invitedIds);
        $invited = [];

        foreach ($invitedIds as $id) {
            $invited[] = new AddedPlanMember($id, $names[$id] ?? '');
        }

        return new AddedPlanMembers($invited, array_values(array_diff($requested, $invitedIds)));
    }

    /**
     * @param  list<string>  $candidates
     * @return list<string> the ids that were put into `invited`
     */
    private function write(User $actor, string $planId, array $candidates): array
    {
        return DB::transaction(function () use ($actor, $planId, $candidates): array {
            $invited = [];

            foreach ($candidates as $userId) {
                $membership = $this->members->findMembership($planId, $userId);

                // Active: nothing to do. Invited: already asked, and asking again would only
                // write a second member.added row for one pending question.
                if ($membership !== null && in_array($membership->status, [MemberStatus::Active->value, MemberStatus::Invited->value], true)) {
                    continue;
                }

                // A `left` or `removed` row is reused, never duplicated - UNIQUE(plan_id, user_id)
                // and §3.5's permanent rows, exactly as AcceptInvite step 7 reuses it. Every
                // field assigned by name: role and status must not fall back to column defaults,
                // and joined_at must be cleared, because it means "joined" and this person has
                // not (yet).
                $member = $membership ?? new PlanMember;
                $member->plan_id = $planId;
                $member->user_id = $userId;
                $member->role = MemberRole::Member->value;
                $member->status = MemberStatus::Invited->value;
                $member->joined_at = null;
                $member->save();

                $this->activity->execute($planId, $actor->id, ActivityType::MemberAdded, RecordActivity::SUBJECT_USER, $userId, []);

                $invited[] = $userId;
            }

            return $invited;
        });
    }
}
