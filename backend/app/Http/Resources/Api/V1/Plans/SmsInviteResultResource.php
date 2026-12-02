<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Plans;

use App\Application\Plans\SmsInviteResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SmsInviteResult */
final class SmsInviteResultResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'phone_number' => $this->phoneNumber,
            /** @var 'sent'|'already_invited'|'failed' */
            'status' => $this->outcome->value,
        ];
    }
}
