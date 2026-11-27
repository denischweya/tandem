<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Scheduling;

use App\Application\Scheduling\PlanEventSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PlanEventSummary */
final class PlanEventResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            /** @format date-time */
            'starts_at' => (string) $this->startsAt->format(DATE_RFC3339_EXTENDED),
            /** @format date-time */
            'ends_at' => (string) $this->endsAt->format(DATE_RFC3339_EXTENDED),
            'timezone' => $this->timezone,
            'location' => $this->location,
            'suggestion_id' => $this->suggestionId,
        ];
    }
}
