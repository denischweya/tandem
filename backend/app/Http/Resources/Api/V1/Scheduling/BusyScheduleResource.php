<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Scheduling;

use App\Application\Scheduling\BusySchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// The caller's own busy data. This Resource is only ever returned from /me routes: no
// endpoint publishes one member's blocks to anyone else.
/** @mixin BusySchedule */
final class BusyScheduleResource extends JsonResource
{
    // The three window fields are null together until the first sync.
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'source' => $this->source,
            /** @format date-time */
            'window_start' => $this->windowStart === null ? null : (string) $this->windowStart->format(DATE_RFC3339_EXTENDED),
            /** @format date-time */
            'window_end' => $this->windowEnd === null ? null : (string) $this->windowEnd->format(DATE_RFC3339_EXTENDED),
            /** @format date-time */
            'synced_at' => $this->syncedAt === null ? null : (string) $this->syncedAt->format(DATE_RFC3339_EXTENDED),
            'blocks' => BusyBlockResource::collection($this->blocks),
        ];
    }
}
