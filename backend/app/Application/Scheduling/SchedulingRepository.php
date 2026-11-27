<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Domain\Scheduling\ParticipantStatus;
use App\Domain\Scheduling\SlotCandidate;
use App\Domain\Scheduling\SuggestionResponse;
use App\Models\AvailabilitySuggestion;
use App\Models\PlanEvent;

/**
 * Persistence for searches, suggestions, responses and events. Every method that takes a
 * $planId scopes by it; none of them checks visibility - findVisibleTo() has always run first.
 */
interface SchedulingRepository
{
    /** @return list<string> user ids of the Plan's active members */
    public function activeMemberIds(string $planId): array;

    /** @return list<string> user ids of the people invited to the Plan who have not answered yet */
    public function invitedMemberIds(string $planId): array;

    /**
     * @param  array{dates: list<string>, windows: list<array{start: string, end: string}>}  $parameters
     * @param  list<SlotCandidate>  $candidates  best first; stored with rank 1..n
     */
    public function storeSearch(string $planId, string $actorId, int $durationMinutes, string $timezone, array $parameters, int $memberCount, int $membersWithData, array $candidates): string;

    public function latestSearch(string $planId, string $viewerId): ?SearchView;

    public function searchView(string $searchId, string $viewerId): SearchView;

    /** A suggestion of $planId's latest search, or null - see AvailabilitySuggestionNotFound. */
    public function currentSuggestion(string $planId, string $suggestionId): ?AvailabilitySuggestion;

    public function respond(string $suggestionId, string $userId, SuggestionResponse $response): void;

    public function suggestionView(string $planId, string $suggestionId, string $viewerId): SuggestionView;

    /** @return array<string, SuggestionResponse> active members' responses, by user id */
    public function responsesFor(string $planId, string $suggestionId): array;

    /** The Plan's confirmed event, row-locked for the rest of the transaction. */
    public function lockConfirmedEvent(string $planId): ?PlanEvent;

    /** @param array<string, ParticipantStatus> $statusByUserId */
    public function replaceParticipants(string $eventId, array $statusByUserId): void;
}
