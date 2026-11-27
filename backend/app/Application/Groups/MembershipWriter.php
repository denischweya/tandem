<?php

declare(strict_types=1);

namespace App\Application\Groups;

use App\Application\People\NotYourPeople;
use App\Application\People\PeopleRepository;
use App\Domain\Groups\GroupLimits;
use App\Models\Group;
use App\Models\GroupMember;
use Illuminate\Validation\ValidationException;

/**
 * The one place group_members rows are inserted, shared by CreateGroup and AddGroupMembers so
 * the two cannot disagree about who may be added. Runs inside the caller's transaction, after
 * the caller has locked whatever serialises the write (the owner row for a create, the Group
 * row for an add).
 *
 * Every refusal is thrown before the first insert, so a refused request writes nothing.
 */
final readonly class MembershipWriter
{
    public const SIZE_MESSAGE = 'A group can have at most '.GroupLimits::MAX_MEMBERS_PER_GROUP.' people.';

    public function __construct(
        private PeopleRepository $people,
        private GroupRepository $groups,
    ) {}

    /**
     * Adds $userIds to $group, skipping anyone already in it (re-adding is idempotent, so a
     * double-tapped "add" does not 422). Returns how many rows were inserted.
     *
     * @param  list<string>  $userIds  already de-duplicated and lowercased by the FormRequest
     *
     * @throws ValidationException when any id is not one of the owner's People, or when the
     *                             Group would pass its size cap
     */
    public function add(Group $group, array $userIds): int
    {
        if ($userIds === []) {
            return 0;
        }

        // All-or-nothing, on purpose. Filtering silently would let a client learn which ids are
        // People by counting what came back, and NotYourPeople's single message would stop
        // being the only answer an arbitrary uuid can get.
        if (count($this->people->filterToPeople($group->owner_id, $userIds)) !== count($userIds)) {
            throw NotYourPeople::on('user_ids');
        }

        $existing = $this->groups->memberIds($group->id);
        $new = array_values(array_diff($userIds, $existing));

        if (! GroupLimits::canAddMembers(count($existing), count($new))) {
            throw ValidationException::withMessages(['user_ids' => [self::SIZE_MESSAGE]]);
        }

        foreach ($new as $userId) {
            $member = new GroupMember;
            $member->group_id = $group->id;
            $member->user_id = $userId;
            $member->save();
        }

        return count($new);
    }
}
