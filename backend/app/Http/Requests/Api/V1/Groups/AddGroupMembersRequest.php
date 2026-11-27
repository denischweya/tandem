<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Groups;

use App\Domain\Groups\GroupLimits;
use App\Http\Requests\Concerns\ReadsUserIds;
use Illuminate\Foundation\Http\FormRequest;

final class AddGroupMembersRequest extends FormRequest
{
    use ReadsUserIds;

    protected function prepareForValidation(): void
    {
        $this->normalizeUserIds();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'user_ids' => ['required', 'array', 'min:1', 'max:'.GroupLimits::MAX_MEMBERS_PER_GROUP],
            'user_ids.*' => ['string', 'uuid'],
        ];
    }
}
