<?php

declare(strict_types=1);

namespace App\Application\Auth;

use App\Domain\Auth\OAuthLinkPolicy;
use App\Domain\Auth\OAuthProvider;
use App\Infrastructure\Auth\OAuth\RevokeAppleRefreshToken;
use App\Infrastructure\Auth\UnusablePasswordHash;
use App\Models\OAuthIdentity;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * DELETE /me/identities/{provider}. Refused when it would leave the account with no way in
 * (OAuthLinkPolicy::canUnlink). Existing sessions are left alone: unlinking removes a way to
 * sign in in future, it is not a sign-out.
 */
final readonly class UnlinkOAuthIdentity
{
    public function execute(User $user, OAuthProvider $provider): void
    {
        DB::transaction(function () use ($user, $provider): void {
            // Locked so two concurrent unlinks of an account's last two identities cannot both
            // see "one other remains" and leave it with none.
            $identities = OAuthIdentity::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->get();

            $identity = $identities->firstWhere('provider', $provider->value);

            if ($identity === null) {
                throw new OAuthIdentityNotLinked;
            }

            $hasPassword = ! UnusablePasswordHash::isUnusable($user->password_hash);

            if (! OAuthLinkPolicy::canUnlink($identities->count(), $hasPassword)) {
                throw new LastSignInMethod;
            }

            $identity->delete();

            // Unlinking Apple also ends the user's Apple authorization of the app, so the
            // next "Continue with Apple" asks again (App Store Review Guideline 5.1.1(v)).
            // Queued after commit: a rolled-back unlink must not revoke, and Apple being slow
            // or down must not fail the unlink.
            RevokeAppleRefreshToken::dispatchFor($identity, 'unlink');
        });
    }
}
