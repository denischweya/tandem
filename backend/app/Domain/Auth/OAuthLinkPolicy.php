<?php

declare(strict_types=1);

namespace App\Domain\Auth;

/**
 * The account-linking rule ADR 0005 set and ADR 0008 carries forward, as one pure decision.
 *
 * An identity links to an existing account by email ONLY when the provider asserts the email
 * is verified. Linking on an unverified address is an account-takeover vector: whoever can get
 * a provider to issue a token naming the victim's address would inherit the victim's account
 * and every Plan in it. So an unverified collision is refused, never linked and never turned
 * into a second account (which would split one person across two rows and leave the address
 * owned by whichever came first).
 *
 * An unverified email with NO collision still creates an account - the address is simply left
 * unverified, exactly like a fresh registration, and the verification email is sent. Refusing
 * would lock out every Google account whose address Google has not verified for no gain: there
 * is nobody to take over.
 */
final class OAuthLinkPolicy
{
    /**
     * @param  bool  $identityKnown  (provider, subject) already has an oauth_identities row
     * @param  bool  $hasEmail  the token carried an email claim
     * @param  bool  $emailVerified  the provider asserts that email is verified
     * @param  bool  $emailOwnedByLiveAccount  an active, unsuspended account has this email
     * @param  bool  $emailOwnedByUnavailableAccount  a soft-deleted or suspended account has it
     */
    public static function decide(
        bool $identityKnown,
        bool $hasEmail,
        bool $emailVerified,
        bool $emailOwnedByLiveAccount,
        bool $emailOwnedByUnavailableAccount,
    ): OAuthLinkOutcome {
        if ($identityKnown) {
            return OAuthLinkOutcome::SignIn;
        }

        if (! $hasEmail) {
            return OAuthLinkOutcome::RejectMissingEmail;
        }

        // Checked before verification: an address held by a deleted or suspended account can be
        // neither linked (the account is closed) nor reused (users.email is unique across
        // soft-deleted rows, and the grace window exists so the owner can change their mind).
        if ($emailOwnedByUnavailableAccount) {
            return OAuthLinkOutcome::RejectUnavailable;
        }

        if ($emailOwnedByLiveAccount) {
            return $emailVerified
                ? OAuthLinkOutcome::LinkExisting
                : OAuthLinkOutcome::RejectUnverifiedCollision;
        }

        return OAuthLinkOutcome::CreateAccount;
    }

    /**
     * Whether an identity can be unlinked without leaving the account with no way to sign in.
     *
     * @param  int  $identityCount  identities the account has now, including the one going
     */
    public static function canUnlink(int $identityCount, bool $hasUsablePassword): bool
    {
        return $hasUsablePassword || $identityCount > 1;
    }
}
