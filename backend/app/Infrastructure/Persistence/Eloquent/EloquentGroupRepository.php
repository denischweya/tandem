<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent;

use App\Application\Groups\GroupMemberView;
use App\Application\Groups\GroupNotFound;
use App\Application\Groups\GroupRepository;
use App\Application\Groups\GroupView;
use App\Application\Plans\CursorPage;
use App\Application\Plans\PageQuery;
use App\Domain\Shared\PageCursor;
use App\Infrastructure\Users\AvatarStorage;
use App\Models\Group;
use App\Models\GroupMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final readonly class EloquentGroupRepository implements GroupRepository
{
    public function __construct(private AvatarStorage $avatars) {}

    public function findOwnedBy(string $groupId, string $ownerId, bool $forUpdate = false): Group
    {
        // Shape and canonical case before any query - PlanRepository::findVisibleTo()'s two
        // guards: a non-uuid against a uuid column is 22P02 and a 500, and an uppercase spelling
        // would give one Group a second URL.
        if (! Str::isUuid($groupId) || $groupId !== strtolower($groupId) || ! Str::isUuid($ownerId)) {
            throw new GroupNotFound;
        }

        $query = Group::query()->whereKey($groupId)->where('owner_id', $ownerId);

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $group = $query->first();

        if ($group === null) {
            throw new GroupNotFound;
        }

        return $group;
    }

    public function listOwnedBy(string $ownerId, PageQuery $query): CursorPage
    {
        if (! Str::isUuid($ownerId)) {
            return new CursorPage([], null);
        }

        $builder = Group::query()
            ->where('owner_id', $ownerId)
            ->orderBy('created_at')
            ->orderBy('id');

        $cursor = $query->cursor;

        if ($cursor !== null) {
            $builder->where(function (Builder $keyset) use ($cursor): void {
                $keyset->where('created_at', '>', $cursor->timestampForQuery())
                    ->orWhere(function (Builder $tie) use ($cursor): void {
                        $tie->where('created_at', $cursor->timestampForQuery())
                            ->where('id', '>', $cursor->id());
                    });
            });
        }

        $size = max(1, min(PageQuery::MAX_LIMIT, $query->limit));
        $rows = $builder->limit($size + 1)->get();
        $page = $rows->take($size);

        $members = $this->membersByGroup(array_values($page->pluck('id')->all()));

        $items = [];

        foreach ($page as $group) {
            $items[] = $this->view($group, $members[$group->id] ?? []);
        }

        $last = $page->last();

        $nextCursor = $rows->count() > $size && $last !== null
            ? PageCursor::fromKeys($last->created_at->toImmutable(), $last->id)->toString()
            : null;

        return new CursorPage($items, $nextCursor);
    }

    public function viewOf(Group $group): GroupView
    {
        return $this->view($group, $this->membersByGroup([$group->id])[$group->id] ?? []);
    }

    public function countOwnedBy(string $ownerId): int
    {
        return Group::query()->where('owner_id', $ownerId)->count();
    }

    public function memberIds(string $groupId): array
    {
        return array_values(GroupMember::query()
            ->where('group_id', $groupId)
            ->pluck('user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    /** @param list<GroupMemberView> $members */
    private function view(Group $group, array $members): GroupView
    {
        return new GroupView(
            $group->id,
            $group->name,
            count($members),
            $members,
            $group->created_at->toImmutable(),
            $group->updated_at->toImmutable(),
        );
    }

    /**
     * One query for every Group on the page. Members whose account is soft-deleted or suspended
     * are left out of what the owner sees - the inner join on users plus SoftDeletes' scope is
     * not available on a plain join, so both are stated - and they are also what PeopleRepository
     * would refuse, so a Group never displays someone it could not add to a Plan.
     *
     * @param  list<mixed>  $groupIds
     * @return array<string, list<GroupMemberView>>
     */
    private function membersByGroup(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        $rows = GroupMember::query()
            ->select('group_members.group_id', 'group_members.user_id', 'group_members.created_at')
            ->addSelect('user_profiles.display_name as display_name')
            ->addSelect('user_profiles.avatar_path as avatar_path')
            ->join('users', 'users.id', '=', 'group_members.user_id')
            ->join('user_profiles', 'user_profiles.user_id', '=', 'group_members.user_id')
            ->whereIn('group_members.group_id', $groupIds)
            ->whereNull('users.deleted_at')
            ->whereNull('users.suspended_at')
            ->orderBy('group_members.created_at')
            ->orderBy('group_members.id')
            ->get();

        $byGroup = [];

        foreach ($rows as $row) {
            $byGroup[$row->group_id][] = new GroupMemberView(
                $row->user_id,
                (string) $row->getAttribute('display_name'),
                Carbon::instance($row->created_at)->toImmutable(),
                $this->avatars->url(is_string($row->getAttribute('avatar_path')) ? $row->getAttribute('avatar_path') : null),
            );
        }

        return $byGroup;
    }
}
