<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Groups;

use App\Application\Groups\GroupMemberView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GroupMemberView */
final class GroupMemberResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'user_id' => $this->userId,
            'display_name' => $this->displayName,
            'avatar_url' => $this->avatarUrl,
            /** @format date-time */
            'added_at' => (string) $this->addedAt->format(DATE_RFC3339_EXTENDED),
        ];
    }
}
