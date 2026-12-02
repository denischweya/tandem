<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\People;

use App\Application\People\PersonView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PersonView */
final class PersonResource extends JsonResource
{
    /**
     * Never the email (blueprint §126) and nothing about which Plans are shared: the same name
     * every co-member already sees in a member list, plus two aggregates.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'user_id' => $this->userId,
            'display_name' => $this->displayName,
            'avatar_url' => $this->avatarUrl,
            'shared_plan_count' => $this->sharedPlanCount,
            /** @format date-time */
            'last_planned_at' => (string) $this->lastPlannedAt->format(DATE_RFC3339_EXTENDED),
        ];
    }
}
