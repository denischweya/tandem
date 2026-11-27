<?php

declare(strict_types=1);

namespace App\Application\Groups;

use App\Domain\Groups\GroupLimits;
use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CreateGroup
{
    public function __construct(
        private GroupRepository $groups,
        private MembershipWriter $members,
    ) {}

    /**
     * One transaction for the Group and its initial members, so a refused member list leaves no
     * empty Group behind. The owner's users row is locked first: it is the one row every
     * concurrent create by the same owner contends on, which is what makes the per-owner count
     * check below race-free without a new table or constraint.
     *
     * @param  list<string>  $userIds
     *
     * @throws GroupLimitReached
     * @throws ValidationException
     */
    public function execute(User $owner, string $name, array $userIds): GroupView
    {
        $group = DB::transaction(function () use ($owner, $name, $userIds): Group {
            User::query()->whereKey($owner->id)->lockForUpdate()->first();

            if (! GroupLimits::canCreateGroup($this->groups->countOwnedBy($owner->id))) {
                throw new GroupLimitReached;
            }

            $group = new Group;
            $group->owner_id = $owner->id;
            $group->name = $name;
            $group->save();

            $this->members->add($group, $userIds);

            return $group;
        });

        return $this->groups->viewOf($group);
    }
}
