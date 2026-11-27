<?php

declare(strict_types=1);

namespace App\Application\Auth;

use App\Domain\Auth\OAuthLinkPolicy;
use App\Domain\Auth\OAuthProvider;
use App\Infrastructure\Auth\UnusablePasswordHash;
use App\Models\OAuthIdentity;
use App\Models\User;

/** GET /me/identities: the caller's linked providers, oldest first. */
final readonly class ListOAuthIdentities
{
    /** @return list<OAuthIdentityView> */
    public function execute(User $user): array
    {
        $identities = OAuthIdentity::query()
            ->where('user_id', $user->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // The same rule UnlinkOAuthIdentity enforces, so `can_unlink` never promises what the
        // DELETE will refuse.
        $canUnlink = OAuthLinkPolicy::canUnlink(
            $identities->count(),
            ! UnusablePasswordHash::isUnusable($user->password_hash),
        );

        return array_values($identities->map(fn (OAuthIdentity $identity): OAuthIdentityView => new OAuthIdentityView(
            OAuthProvider::from($identity->provider),
            $identity->email,
            $identity->created_at->toDateTimeImmutable(),
            $canUnlink,
        ))->all());
    }
}
