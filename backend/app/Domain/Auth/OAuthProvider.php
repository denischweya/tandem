<?php

declare(strict_types=1);

namespace App\Domain\Auth;

/**
 * An identity provider a user can sign in with (blueprint §66, ADR 0008). The value is the
 * path segment of POST /auth/oauth/{provider} and the `provider` column of oauth_identities.
 * Never published as a schema: routes take the string and resolve it with tryFrom().
 */
enum OAuthProvider: string
{
    case Apple = 'apple';
    case Google = 'google';
}
