<?php

declare(strict_types=1);

namespace App\Domain\Auth;

enum OAuthLinkOutcome
{
    /** The (provider, subject) pair is already linked: sign in as its user. */
    case SignIn;

    /** A live account owns the provider-verified email: attach the identity to it. */
    case LinkExisting;

    /** Nobody owns the email: create an account for it. */
    case CreateAccount;

    /** A live account owns the email, but the provider does not vouch for it. */
    case RejectUnverifiedCollision;

    /** The email belongs to an account that is deleted (in its grace window) or suspended. */
    case RejectUnavailable;

    /** No identity, and the provider gave no email to find or create an account by. */
    case RejectMissingEmail;
}
