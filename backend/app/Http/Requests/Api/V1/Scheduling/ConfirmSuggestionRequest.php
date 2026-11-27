<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Scheduling;

use Illuminate\Foundation\Http\FormRequest;

final class ConfirmSuggestionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $location = $this->input('location');

        if (is_string($location)) {
            $trimmed = trim($location);
            $this->merge(['location' => $trimmed === '' ? null : $trimmed]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
