<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent;

use App\Application\Plans\CursorPage;
use App\Application\Plans\InvitationNotFound;
use App\Application\Plans\PageQuery;
use App\Application\Plans\PlanInvitationRepository;
use App\Application\Plans\PlanInvitationView;
use App\Domain\Plans\MemberStatus;
use App\Domain\Plans\PlanStatus;
use App\Domain\Shared\PageCursor;
use App\Models\PlanMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final readonly class EloquentPlanInvitationRepository implements PlanInvitationRepository
{
    public function findInvitation(string $planId, string $userId, bool $forUpdate = false): PlanMember
    {
        if (! Str::isUuid($planId) || $planId !== strtolower($planId) || ! Str::isUuid($userId)) {
            throw new InvitationNotFound;
        }

        $query = PlanMember::query()
            ->where('plan_id', $planId)
            ->where('user_id', $userId)
            ->where('status', MemberStatus::Invited->value);

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $member = $query->first();

        if ($member === null) {
            throw new InvitationNotFound;
        }

        return $member;
    }

    public function listInvitationsFor(string $userId, PageQuery $query): CursorPage
    {
        if (! Str::isUuid($userId)) {
            return new CursorPage([], null);
        }

        // Every column qualified: plans and user_profiles both carry id, created_at and
        // updated_at. The owner's display name and the active member count are the two facts
        // InvitePreview already shows a link holder, and nothing more.
        $builder = PlanMember::query()
            ->select('plan_members.id', 'plan_members.plan_id', 'plan_members.updated_at')
            ->addSelect('plans.title as plan_title')
            ->addSelect('owner_profiles.display_name as owner_display_name')
            ->selectSub(
                PlanMember::query()
                    ->from('plan_members as active_members')
                    ->selectRaw('count(*)')
                    ->whereColumn('active_members.plan_id', 'plan_members.plan_id')
                    ->where('active_members.status', MemberStatus::Active->value),
                'active_member_count',
            )
            ->join('plans', 'plans.id', '=', 'plan_members.plan_id')
            ->leftJoin('user_profiles as owner_profiles', 'owner_profiles.user_id', '=', 'plans.owner_id')
            ->where('plan_members.user_id', $userId)
            ->where('plan_members.status', MemberStatus::Invited->value)
            ->where('plans.status', PlanStatus::Active->value)
            ->orderByDesc('plan_members.updated_at')
            ->orderByDesc('plan_members.id');

        $cursor = $query->cursor;

        if ($cursor !== null) {
            $builder->where(function (Builder $keyset) use ($cursor): void {
                $keyset->where('plan_members.updated_at', '<', $cursor->timestampForQuery())
                    ->orWhere(function (Builder $tie) use ($cursor): void {
                        $tie->where('plan_members.updated_at', $cursor->timestampForQuery())
                            ->where('plan_members.id', '<', $cursor->id());
                    });
            });
        }

        $size = max(1, min(PageQuery::MAX_LIMIT, $query->limit));
        $rows = $builder->limit($size + 1)->get();
        $page = $rows->take($size);

        $items = [];

        foreach ($page as $row) {
            $items[] = new PlanInvitationView(
                $row->plan_id,
                (string) $row->getAttribute('plan_title'),
                (string) $row->getAttribute('owner_display_name'),
                (int) $row->getAttribute('active_member_count'),
                Carbon::instance($row->updated_at)->toImmutable(),
            );
        }

        $last = $page->last();

        $nextCursor = $rows->count() > $size && $last !== null
            ? PageCursor::fromKeys($last->updated_at->toImmutable(), $last->id)->toString()
            : null;

        return new CursorPage($items, $nextCursor);
    }
}
