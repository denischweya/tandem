<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Groups;

use App\Application\Plans\AddedPlanMembers;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AddedPlanMembers */
final class AddedPlanMembersResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'invited' => AddedPlanMemberResource::collection($this->invited),
            /** @var list<string> */
            'unchanged_user_ids' => $this->unchanged,
        ];
    }
}
