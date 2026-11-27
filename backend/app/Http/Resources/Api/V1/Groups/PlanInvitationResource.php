<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Groups;

use App\Application\Plans\PlanInvitationView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PlanInvitationView */
final class PlanInvitationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'plan_id' => $this->planId,
            'plan_title' => $this->planTitle,
            'owner_display_name' => $this->ownerDisplayName,
            'member_count' => $this->memberCount,
            /** @format date-time */
            'invited_at' => (string) $this->invitedAt->format(DATE_RFC3339_EXTENDED),
        ];
    }
}
