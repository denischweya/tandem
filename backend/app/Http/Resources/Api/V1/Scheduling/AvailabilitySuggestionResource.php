<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Scheduling;

use App\Application\Scheduling\SuggestionView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SuggestionView */
final class AvailabilitySuggestionResource extends JsonResource
{
    // free/maybe/busy/unknown are the engine's counts over member_count members, computed from
    // calendars when the search ran; responses are what members have since said. Neither ever
    // names a member. viewer_response is the signed-in user's own answer, or null.
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'search_id' => $this->searchId,
            'rank' => $this->rank,
            /** @format date-time */
            'starts_at' => (string) $this->startsAt->format(DATE_RFC3339_EXTENDED),
            /** @format date-time */
            'ends_at' => (string) $this->endsAt->format(DATE_RFC3339_EXTENDED),
            'score' => $this->score,
            'member_count' => $this->memberCount,
            'free_count' => $this->freeCount,
            'maybe_count' => $this->maybeCount,
            'busy_count' => $this->busyCount,
            'unknown_count' => $this->unknownCount,
            'responses' => [
                'available' => $this->availableResponses,
                'maybe' => $this->maybeResponses,
                'unavailable' => $this->unavailableResponses,
            ],
            'viewer_response' => $this->viewerResponse,
            'is_confirmed' => $this->isConfirmed,
        ];
    }
}
