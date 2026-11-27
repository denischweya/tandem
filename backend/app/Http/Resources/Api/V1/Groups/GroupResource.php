<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Groups;

use App\Application\Groups\GroupView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GroupView */
final class GroupResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'member_count' => $this->memberCount,
            'members' => GroupMemberResource::collection($this->members),
            /** @format date-time */
            'created_at' => (string) $this->createdAt->format(DATE_RFC3339_EXTENDED),
            /** @format date-time */
            'updated_at' => (string) $this->updatedAt->format(DATE_RFC3339_EXTENDED),
        ];
    }
}
