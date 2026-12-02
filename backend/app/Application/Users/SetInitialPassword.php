<?php

declare(strict_types=1);

namespace App\Application\Users;

use App\Infrastructure\Auth\UnusablePasswordHash;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final readonly class SetInitialPassword
{
    /**
     * Gives an account that has no password its first one.
     *
     * Two kinds of account are in that state: one registered with an email and a name only
     * (Register), and one created through Google or Apple (OAuthSignIn). Both carry
     * UnusablePasswordHash, and for both the caller's session is the whole authorization -
     * it is the session registration or the provider sign-in issued.
     *
     * That is only safe because this never REPLACES a password. If it did, anyone holding a
     * session for a moment - a borrowed phone, a leaked access token - could lock the owner
     * out without knowing the current password. An account that already has one is refused
     * (PasswordAlreadySet); its owner changes it through forgot-password, which proves
     * control of the address and revokes every session.
     *
     * No session is revoked here, unlike ResetPassword: nothing was compromised and no
     * credential was replaced, so there is no older credential whose sessions should die.
     *
     * The row is locked and re-read so two concurrent calls cannot both see "no password"
     * and the later one silently overwrite the earlier.
     *
     * @throws PasswordAlreadySet
     */
    public function execute(User $user, string $password): User
    {
        return DB::transaction(function () use ($user, $password): User {
            // ?? $user: the caller is authenticated, so the row exists; the fallback only keeps
            // this from being a second place that decides what a missing row means.
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first() ?? $user;

            if (! UnusablePasswordHash::isUnusable($locked->password_hash)) {
                throw new PasswordAlreadySet;
            }

            $locked->password_hash = Hash::make($password);
            $locked->save();

            return $locked->refresh();
        });
    }
}
