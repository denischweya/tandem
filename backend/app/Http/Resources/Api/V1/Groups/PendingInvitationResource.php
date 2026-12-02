<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Groups;

use App\Application\Plans\PendingInvitationView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PendingInvitationView */
final class PendingInvitationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'user_id' => $this->userId,
            'display_name' => $this->displayName,
            'avatar_url' => $this->avatarUrl,
            /** @format date-time */
            'invited_at' => (string) $this->invitedAt->format(DATE_RFC3339_EXTENDED),
        ];
    }
}
