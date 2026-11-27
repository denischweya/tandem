<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Groups;

use App\Application\Plans\AddedPlanMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AddedPlanMember */
final class AddedPlanMemberResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'user_id' => $this->userId,
            'display_name' => $this->displayName,
        ];
    }
}
