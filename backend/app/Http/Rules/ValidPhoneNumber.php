<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Domain\Shared\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * Delegates to the domain value object, as ValidEmail does and for the same reason: the
 * request reads its numbers back through PhoneNumber::fromString() with no try/catch, so a
 * second definition of "is this a phone number" would leave whatever falls between the two
 * as a 500 rather than a 422.
 */
final class ValidPhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute must be a phone number in international format, like +254712345678.');

            return;
        }

        try {
            PhoneNumber::fromString($value);
        } catch (InvalidArgumentException) {
            $fail('The :attribute must be a phone number in international format, like +254712345678.');
        }
    }
}
