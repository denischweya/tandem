<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent;

use App\Application\People\PeopleRepository;
use App\Application\People\PersonView;
use App\Application\Plans\CursorPage;
use App\Application\Plans\PageQuery;
use App\Domain\Plans\MemberStatus;
use App\Domain\Shared\PageCursor;
use App\Infrastructure\Users\AvatarStorage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PeopleRepository's single definition of "People", as one self-join on plan_members:
 *
 *   mine.user_id = viewer, mine.status = active
 *   other.plan_id = mine.plan_id, other.user_id <> viewer, other.status = active
 *   other's account neither soft-deleted nor suspended
 *
 * Both directions are indexed already (plan_members(user_id), plan_members(plan_id)), so no
 * new index is needed. UNIQUE(plan_id, user_id) makes count(*) per other user the number of
 * distinct shared Plans.
 */
final readonly class EloquentPeopleRepository implements PeopleRepository
{
    public function __construct(private AvatarStorage $avatars) {}

    public function listFor(string $viewerId, ?string $search, PageQuery $query): CursorPage
    {
        if (! Str::isUuid($viewerId)) {
            return new CursorPage([], null);
        }

        $builder = $this->people($viewerId)
            ->join('user_profiles', 'user_profiles.user_id', '=', 'other.user_id')
            ->select('other.user_id')
            ->addSelect('user_profiles.display_name')
            ->addSelect('user_profiles.avatar_path')
            ->selectRaw('count(*) as shared_plan_count')
            ->selectRaw('max(plans.created_at) as last_planned_at')
            ->groupBy('other.user_id', 'user_profiles.display_name', 'user_profiles.avatar_path')
            ->orderByDesc('last_planned_at')
            ->orderByDesc('other.user_id');

        if ($search !== null && $search !== '') {
            // Escaped, so a client's % or _ is a literal character and not a wildcard that
            // turns a search into "everyone" - harmless inside People, but not what was asked.
            $builder->where('user_profiles.display_name', 'ilike', '%'.addcslashes($search, '\\%_').'%');
        }

        $cursor = $query->cursor;

        if ($cursor !== null) {
            // A row-value comparison on the aggregate: (max, id) < (cursor timestamp, cursor id)
            // is exactly "after this row" in a DESC, DESC order, ties included.
            $builder->havingRaw(
                '(max(plans.created_at), other.user_id) < (?::timestamptz, ?::uuid)',
                [$cursor->timestampForQuery(), $cursor->id()],
            );
        }

        $size = max(1, min(PageQuery::MAX_LIMIT, $query->limit));
        $rows = $builder->limit($size + 1)->get();
        $page = $rows->take($size);

        $items = [];

        foreach ($page as $row) {
            $items[] = new PersonView(
                (string) $row->user_id,
                (string) $row->display_name,
                (int) $row->shared_plan_count,
                Carbon::parse((string) $row->last_planned_at)->toImmutable(),
                $this->avatars->url(is_string($row->avatar_path) ? $row->avatar_path : null),
            );
        }

        $last = $items === [] ? null : $items[count($items) - 1];

        $nextCursor = $rows->count() > $size && $last !== null
            ? PageCursor::fromKeys($last->lastPlannedAt, $last->userId)->toString()
            : null;

        return new CursorPage($items, $nextCursor);
    }

    public function filterToPeople(string $viewerId, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(
            $userIds,
            // Lowercase only: an uppercase spelling is not the canonical id, and the FormRequests
            // lowercase before this is reached, so anything else here is not a person.
            fn (string $id): bool => Str::isUuid($id) && $id === strtolower($id),
        )));

        if ($ids === [] || ! Str::isUuid($viewerId)) {
            return [];
        }

        return array_values($this->people($viewerId)
            ->whereIn('other.user_id', $ids)
            ->distinct()
            ->pluck('other.user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function displayNames(array $userIds): array
    {
        $ids = array_values(array_filter($userIds, fn (string $id): bool => Str::isUuid($id)));

        if ($ids === []) {
            return [];
        }

        $names = [];

        foreach (DB::table('user_profiles')->whereIn('user_id', $ids)->get(['user_id', 'display_name']) as $row) {
            $names[(string) $row->user_id] = (string) $row->display_name;
        }

        return $names;
    }

    /** The People join, before any select: see the class docblock. */
    private function people(string $viewerId): Builder
    {
        return DB::table('plan_members as mine')
            ->join('plan_members as other', function ($join) use ($viewerId): void {
                $join->on('other.plan_id', '=', 'mine.plan_id')
                    ->where('other.user_id', '<>', $viewerId)
                    ->where('other.status', '=', MemberStatus::Active->value);
            })
            ->join('plans', 'plans.id', '=', 'mine.plan_id')
            ->join('users', 'users.id', '=', 'other.user_id')
            ->where('mine.user_id', $viewerId)
            ->where('mine.status', MemberStatus::Active->value)
            ->whereNull('users.deleted_at')
            ->whereNull('users.suspended_at');
    }
}
