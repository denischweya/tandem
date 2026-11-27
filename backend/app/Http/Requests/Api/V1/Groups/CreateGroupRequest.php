<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Groups;

use App\Domain\Groups\GroupLimits;
use App\Http\Requests\Concerns\ReadsUserIds;
use Illuminate\Foundation\Http\FormRequest;

final class CreateGroupRequest extends FormRequest
{
    use ReadsUserIds;

    protected function prepareForValidation(): void
    {
        $this->normalizeUserIds();
    }

    /**
     * `name` is the owner's private label ("The Boys") and is never shown to the people in the
     * Group. `user_ids` is optional so a Group can be created empty and filled later; every id
     * must be one of the owner's People (enforced in the use case, as a 422 on `user_ids`).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.GroupLimits::MAX_NAME_LENGTH],
            'user_ids' => ['sometimes', 'array', 'max:'.GroupLimits::MAX_MEMBERS_PER_GROUP],
            'user_ids.*' => ['string', 'uuid'],
        ];
    }
}
