<?php

declare(strict_types=1);

use App\Domain\Auth\OAuthLinkOutcome;
use App\Domain\Auth\OAuthLinkPolicy;

// Plain PHPUnit, no container: the linking rule (ADR 0008, carried forward from ADR 0005) is a
// pure decision and is pinned here without a database, like RotationPolicyTest.

function decideLink(
    bool $identityKnown = false,
    bool $hasEmail = true,
    bool $emailVerified = true,
    bool $live = false,
    bool $unavailable = false,
): OAuthLinkOutcome {
    return OAuthLinkPolicy::decide($identityKnown, $hasEmail, $emailVerified, $live, $unavailable);
}

it('signs a known identity in, whatever its email says', function (): void {
    expect(decideLink(identityKnown: true, hasEmail: false))->toBe(OAuthLinkOutcome::SignIn);
    expect(decideLink(identityKnown: true, emailVerified: false, live: true))->toBe(OAuthLinkOutcome::SignIn);
    expect(decideLink(identityKnown: true, unavailable: true))->toBe(OAuthLinkOutcome::SignIn);
});

it('links to a live account only on a provider-verified email', function (): void {
    expect(decideLink(live: true))->toBe(OAuthLinkOutcome::LinkExisting);
    expect(decideLink(live: true, emailVerified: false))->toBe(OAuthLinkOutcome::RejectUnverifiedCollision);
});

it('creates an account when nobody owns the email, verified or not', function (): void {
    expect(decideLink())->toBe(OAuthLinkOutcome::CreateAccount);
    expect(decideLink(emailVerified: false))->toBe(OAuthLinkOutcome::CreateAccount);
});

it('refuses an email held by a deleted or suspended account, even a verified one', function (): void {
    expect(decideLink(unavailable: true))->toBe(OAuthLinkOutcome::RejectUnavailable);
    expect(decideLink(unavailable: true, emailVerified: false))->toBe(OAuthLinkOutcome::RejectUnavailable);
});

it('refuses an unknown identity with no email', function (): void {
    expect(decideLink(hasEmail: false, emailVerified: false))->toBe(OAuthLinkOutcome::RejectMissingEmail);
});

it('allows an unlink only when another way in remains', function (): void {
    expect(OAuthLinkPolicy::canUnlink(1, false))->toBeFalse();
    expect(OAuthLinkPolicy::canUnlink(1, true))->toBeTrue();
    expect(OAuthLinkPolicy::canUnlink(2, false))->toBeTrue();
});
