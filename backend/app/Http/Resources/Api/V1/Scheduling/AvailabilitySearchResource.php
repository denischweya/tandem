<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Scheduling;

use App\Application\Scheduling\SearchView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SearchView */
final class AvailabilitySearchResource extends JsonResource
{
    // dates and time_windows are what was actually searched, after defaults and range
    // expansion. member_count is everyone asked: active members plus pending invitees.
    // members_with_data of them had synced calendar data; the rest count as unknown in every
    // suggestion (pending invitees always do).
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'plan_id' => $this->planId,
            'duration_minutes' => $this->durationMinutes,
            'timezone' => $this->timezone,
            /** @var list<string> */
            'dates' => $this->dates,
            /** @var list<array{start: string, end: string}> */
            'time_windows' => $this->windows,
            'member_count' => $this->memberCount,
            'members_with_data' => $this->membersWithData,
            /** @format date-time */
            'created_at' => (string) $this->createdAt->format(DATE_RFC3339_EXTENDED),
            'suggestions' => AvailabilitySuggestionResource::collection($this->suggestions),
        ];
    }
}
