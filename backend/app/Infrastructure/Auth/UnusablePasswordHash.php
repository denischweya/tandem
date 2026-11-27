<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth;

/**
 * The password_hash an account created through Google or Apple sign-in gets: a well-formed
 * bcrypt string that no password verifies against, and that is recognisable as "no password
 * has been set" - the same idea as Django's set_unusable_password().
 *
 * users.password_hash is NOT NULL, and ADR 0009 reopens the schema for the oauth tables only,
 * not for `users`; so "this account has no password" is encoded in the value instead of a new
 * nullable column. A bcrypt-FORMAT value (not a marker like "!") because the model's `hashed`
 * cast re-hashes anything Hash::isHashed() does not recognise - which would turn a marker into
 * the hash of a known string - and because BcryptHasher::check() throws on a non-bcrypt value,
 * which would make a password attempt against an OAuth-only account a 500.
 *
 * The 53 characters after the cost are a salt and digest no one has a preimage for: they were
 * written, not computed, so finding a password that verifies would mean breaking bcrypt. The
 * cost is taken from config so a password attempt against an OAuth-only account costs the same
 * as one against any other account (see DummyPasswordHash for the measured reason that matters).
 *
 * A password reset (POST /auth/reset-password) overwrites it with a real hash, which is how an
 * OAuth-only user gains a password - and so a second way in.
 */
final class UnusablePasswordHash
{
    private const DIGEST = 'TandemOAuthOnlyAccountNoPasswordWasEverSetForThisUser';

    public static function value(): string
    {
        $rounds = (int) config('hashing.bcrypt.rounds', 12);

        return sprintf('$2y$%02d$%s', max(4, min(31, $rounds)), self::DIGEST);
    }

    public static function isUnusable(string $hash): bool
    {
        return strlen($hash) === 60 && str_starts_with($hash, '$2y$') && substr($hash, 7) === self::DIGEST;
    }
}
