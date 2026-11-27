<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent;

use App\Application\Scheduling\SchedulingRepository;
use App\Application\Scheduling\SearchView;
use App\Application\Scheduling\SuggestionView;
use App\Domain\Plans\MemberStatus;
use App\Domain\Scheduling\EventStatus;
use App\Domain\Scheduling\SuggestionResponse;
use App\Models\AvailabilityResponse;
use App\Models\AvailabilitySearch;
use App\Models\AvailabilitySuggestion;
use App\Models\EventParticipant;
use App\Models\PlanEvent;
use App\Models\PlanMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class EloquentSchedulingRepository implements SchedulingRepository
{
    public function activeMemberIds(string $planId): array
    {
        $ids = PlanMember::query()
            ->where('plan_id', $planId)
            ->where('status', MemberStatus::Active->value)
            ->orderBy('joined_at')
            ->orderBy('id')
            ->pluck('user_id')
            ->all();

        return array_values(array_map(fn (mixed $id): string => is_string($id) ? $id : '', $ids));
    }

    public function invitedMemberIds(string $planId): array
    {
        $ids = PlanMember::query()
            ->where('plan_id', $planId)
            ->where('status', MemberStatus::Invited->value)
            ->orderBy('id')
            ->pluck('user_id')
            ->all();

        return array_values(array_map(fn (mixed $id): string => is_string($id) ? $id : '', $ids));
    }

    public function storeSearch(string $planId, string $actorId, int $durationMinutes, string $timezone, array $parameters, int $memberCount, int $membersWithData, array $candidates): string
    {
        $search = new AvailabilitySearch;
        $search->plan_id = $planId;
        $search->created_by = $actorId;
        $search->duration_minutes = $durationMinutes;
        $search->timezone = $timezone;
        $search->parameters = $parameters;
        $search->member_count = $memberCount;
        $search->members_with_data = $membersWithData;
        $search->save();

        $now = Carbon::now();
        $rows = [];

        foreach ($candidates as $index => $candidate) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'search_id' => $search->id,
                'plan_id' => $planId,
                'rank' => $index + 1,
                'starts_at' => Carbon::instance($candidate->start),
                'ends_at' => Carbon::instance($candidate->end),
                'score' => $candidate->score,
                'free_count' => $candidate->freeCount,
                'maybe_count' => $candidate->maybeCount,
                'busy_count' => $candidate->busyCount,
                'unknown_count' => $candidate->unknownCount,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            AvailabilitySuggestion::query()->insert($rows);
        }

        return $search->id;
    }

    public function latestSearch(string $planId, string $viewerId): ?SearchView
    {
        $id = $this->latestSearchId($planId);

        return $id === null ? null : $this->searchView($id, $viewerId);
    }

    public function searchView(string $searchId, string $viewerId): SearchView
    {
        $search = AvailabilitySearch::query()->with('suggestions')->find($searchId)
            ?? throw new RuntimeException("availability search {$searchId} does not exist.");

        $suggestions = $this->views($search->plan_id, array_values($search->suggestions->all()), $viewerId, $search->member_count);

        return new SearchView(
            id: $search->id,
            planId: $search->plan_id,
            durationMinutes: $search->duration_minutes,
            timezone: $search->timezone,
            dates: $search->parameters['dates'],
            // jsonb stores object keys shortest-first; restore the published start/end order.
            windows: array_map(fn (array $w): array => ['start' => $w['start'], 'end' => $w['end']], $search->parameters['windows']),
            memberCount: $search->member_count,
            membersWithData: $search->members_with_data,
            createdAt: $search->created_at->toImmutable(),
            suggestions: $suggestions,
        );
    }

    public function currentSuggestion(string $planId, string $suggestionId): ?AvailabilitySuggestion
    {
        // The same shape guard findVisibleTo() applies to {plan}: a non-uuid against a uuid
        // column is Postgres 22P02 and a 500, and an uppercase spelling is not canonical.
        if (! Str::isUuid($suggestionId) || $suggestionId !== strtolower($suggestionId)) {
            return null;
        }

        $latest = $this->latestSearchId($planId);

        if ($latest === null) {
            return null;
        }

        return AvailabilitySuggestion::query()
            ->with('search')
            ->where('id', $suggestionId)
            ->where('plan_id', $planId)
            ->where('search_id', $latest)
            ->first();
    }

    public function respond(string $suggestionId, string $userId, SuggestionResponse $response): void
    {
        $now = Carbon::now();

        AvailabilityResponse::query()->upsert(
            [[
                'id' => (string) Str::uuid7(),
                'suggestion_id' => $suggestionId,
                'user_id' => $userId,
                'response' => $response->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['suggestion_id', 'user_id'],
            ['response', 'updated_at'],
        );
    }

    public function suggestionView(string $planId, string $suggestionId, string $viewerId): SuggestionView
    {
        $suggestion = AvailabilitySuggestion::query()->with('search')->where('plan_id', $planId)->find($suggestionId)
            ?? throw new RuntimeException("availability suggestion {$suggestionId} does not exist.");

        return $this->views($planId, [$suggestion], $viewerId, $suggestion->search->member_count)[0];
    }

    public function responsesFor(string $planId, string $suggestionId): array
    {
        $responses = [];

        foreach ($this->activeResponses($planId)->where('suggestion_id', $suggestionId)->get() as $row) {
            $response = SuggestionResponse::tryFrom($row->response);

            if ($response !== null) {
                $responses[$row->user_id] = $response;
            }
        }

        return $responses;
    }

    public function lockConfirmedEvent(string $planId): ?PlanEvent
    {
        return PlanEvent::query()
            ->where('plan_id', $planId)
            ->where('status', EventStatus::Confirmed->value)
            ->lockForUpdate()
            ->first();
    }

    public function replaceParticipants(string $eventId, array $statusByUserId): void
    {
        EventParticipant::query()->where('event_id', $eventId)->delete();

        $now = Carbon::now();
        $rows = [];

        foreach ($statusByUserId as $userId => $status) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'event_id' => $eventId,
                'user_id' => $userId,
                'status' => $status->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            EventParticipant::query()->insert($rows);
        }
    }

    private function latestSearchId(string $planId): ?string
    {
        $id = AvailabilitySearch::query()
            ->where('plan_id', $planId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * Responses from people who are still active members. A member who left keeps their row
     * (it is theirs, and rejoining restores it) but stops counting.
     *
     * @return Builder<AvailabilityResponse>
     */
    private function activeResponses(string $planId): Builder
    {
        return AvailabilityResponse::query()->whereExists(fn ($member) => $member
            ->select(DB::raw(1))
            ->from('plan_members')
            ->whereColumn('plan_members.user_id', 'availability_responses.user_id')
            ->where('plan_members.plan_id', $planId)
            ->where('plan_members.status', MemberStatus::Active->value));
    }

    /**
     * @param  list<AvailabilitySuggestion>  $suggestions
     * @return list<SuggestionView>
     */
    private function views(string $planId, array $suggestions, string $viewerId, int $memberCount): array
    {
        if ($suggestions === []) {
            return [];
        }

        $ids = array_map(fn (AvailabilitySuggestion $s): string => $s->id, $suggestions);

        $tally = [];
        $viewer = [];

        foreach ($this->activeResponses($planId)->whereIn('suggestion_id', $ids)->get() as $row) {
            $tally[$row->suggestion_id][$row->response] = ($tally[$row->suggestion_id][$row->response] ?? 0) + 1;

            if ($row->user_id === $viewerId) {
                $viewer[$row->suggestion_id] = $row->response;
            }
        }

        $confirmedFrom = PlanEvent::query()
            ->where('plan_id', $planId)
            ->where('status', EventStatus::Confirmed->value)
            ->value('suggestion_id');

        return array_map(fn (AvailabilitySuggestion $s): SuggestionView => new SuggestionView(
            id: $s->id,
            searchId: $s->search_id,
            rank: $s->rank,
            startsAt: $s->starts_at->toImmutable(),
            endsAt: $s->ends_at->toImmutable(),
            score: $s->score,
            freeCount: $s->free_count,
            maybeCount: $s->maybe_count,
            busyCount: $s->busy_count,
            unknownCount: $s->unknown_count,
            memberCount: $memberCount,
            availableResponses: $tally[$s->id][SuggestionResponse::Available->value] ?? 0,
            maybeResponses: $tally[$s->id][SuggestionResponse::Maybe->value] ?? 0,
            unavailableResponses: $tally[$s->id][SuggestionResponse::Unavailable->value] ?? 0,
            viewerResponse: $viewer[$s->id] ?? null,
            isConfirmed: $confirmedFrom === $s->id,
        ), $suggestions);
    }
}
