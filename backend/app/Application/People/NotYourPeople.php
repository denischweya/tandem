<?php

declare(strict_types=1);

namespace App\Application\People;

use Illuminate\Validation\ValidationException;

/**
 * The one refusal for "at least one of these user ids is not someone you share a Plan with",
 * whether the id is unknown, malformed past the request rules, soft-deleted, suspended, the
 * caller themselves, or a real user with no shared Plan. One message for all of them, on the
 * field that carried the ids, and never naming which id failed: a per-id answer would turn
 * every group or plan add into an oracle for whether an arbitrary uuid is a Tandem account.
 */
final class NotYourPeople
{
    public const MESSAGE = 'You can only add people you already share a Plan with.';

    public static function on(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => [self::MESSAGE]]);
    }
}
