<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class SetPasswordRequest extends FormRequest
{
    /**
     * The same length-only rule as RegisterRequest and ResetPasswordRequest - see
     * RegisterRequest::rules() for why there are no composition rules and no breach lookup,
     * and for why that reasoning sits in a method docblock and not above the key.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', Password::min(8)],
        ];
    }
}
