<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Groups;

use App\Domain\Groups\GroupLimits;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateGroupRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.GroupLimits::MAX_NAME_LENGTH],
        ];
    }
}
