<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Scheduling;

use Illuminate\Foundation\Http\FormRequest;

final class RespondToSuggestionRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'response' => ['required', 'string', 'in:available,maybe,unavailable'],
        ];
    }
}
