<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Scheduling;

use App\Application\Scheduling\BusyBlockView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BusyBlockView */
final class BusyBlockResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            /** @format date-time */
            'start' => (string) $this->startsAt->format(DATE_RFC3339_EXTENDED),
            /** @format date-time */
            'end' => (string) $this->endsAt->format(DATE_RFC3339_EXTENDED),
            'tentative' => $this->tentative,
        ];
    }
}
