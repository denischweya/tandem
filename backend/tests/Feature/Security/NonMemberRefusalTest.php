<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/**
 * Spec §17.2 suite 1: for every Plan route that names a Plan, a signed-in user who is not a
 * member of that Plan gets 404 and the one PlanNotVisible body - never 403, never 200, never
 * 500.
 *
 * Enumerated off Laravel's route table, not off a list written here, so a Plan route added
 * without any refusal coverage fails this file instead of being skipped by it. The devices
 * that stop that derivation from passing vacuously, all three of which have a break step below:
 *
 *   1. planRouteKeys() is compared against a hand-written list of sixteen. The derived list
 *      and the literal cannot be emptied together.
 *   2. Every loop increments $checked and every test ends with expect($checked)->toBe(n). A
 *      filter that matches nothing fails here, loudly, naming the number it expected.
 *   3. The owner-side control asserts the SAME eleven routes answer 200/201/204 for the Plan's
 *      owner. Without it, a fixture whose Plan did not exist would satisfy the non-member suite
 *      with the membership check deleted.
 *
 * Bodies are compared as strings, never with assertJsonPath: a closure's JsonResponse is
 * compact and Laravel's own 404s are pretty-printed, and the whole point of §5.1's rejection of
 * Route::whereUuid is that one route must not answer two bodies. See
 * tests/Feature/Security/RefusalSeamTest.php's docblock.
 *
 * Neither test calls forgetAuthenticatedUser(), and that is a decision rather than an
 * omission: each one uses a single bearer token for every request it makes, so the user
 * Sanctum's guard caches on the first request is the right user on all the rest. A second actor
 * added to either test needs the call added with it.
 */
it('accounts for every api/v1 route as Wave 1a, a Plan route, or a named exemption', function (): void {
    // Spec §8's fourteen Plan routes, plus the chat feature's six message routes (read, send,
    // edit, delete, react, unreact), plus the scheduling sub-project's five (search, list
    // suggestions, respond, confirm, cancel the event), plus texting an invite link. Sorted ascending, which is the order
    // planRouteKeys() returns.
    $expected = [
        'delete /plans/{plan}',
        'delete /plans/{plan}/event',
        'delete /plans/{plan}/invitations/{invitee}',
        'delete /plans/{plan}/invites/{invite}',
        'delete /plans/{plan}/members/{user}',
        'delete /plans/{plan}/messages/{message}',
        'delete /plans/{plan}/messages/{message}/reactions/{reaction}',
        'get /plans',
        'get /plans/{plan}',
        'get /plans/{plan}/activity',
        'get /plans/{plan}/invitations',
        'get /plans/{plan}/invites',
        'get /plans/{plan}/members',
        'get /plans/{plan}/messages',
        'get /plans/{plan}/suggestions',
        'patch /plans/{plan}',
        'patch /plans/{plan}/members/{user}',
        'patch /plans/{plan}/messages/{message}',
        'post /plans',
        'post /plans/{plan}/archive',
        'post /plans/{plan}/availability-searches',
        'post /plans/{plan}/invites',
        'post /plans/{plan}/invites/sms',
        'post /plans/{plan}/join',
        'post /plans/{plan}/members',
        'post /plans/{plan}/messages',
        'post /plans/{plan}/messages/{message}/reactions',
        'post /plans/{plan}/suggestions/{suggestion}/confirm',
        'put /plans/{plan}/suggestions/{suggestion}/response',
    ];

    // Both directions at once: a Plan route missing from the matrix fails, and a matrix entry
    // for a route that no longer exists fails. The count is the one assertion a simultaneous
    // emptying of both sides cannot satisfy - the same shape as the envelope/bodyless pair
    // counter in tests/Feature/Contract/OpenApiContractTest.php.
    expect(planRouteKeys())->toBe($expected);
    expect(planRouteKeys())->toHaveCount(29);

    // A payload row per route, checked here rather than discovered as a RuntimeException in
    // the middle of a loop three tests later.
    $payloadKeys = array_keys(planRoutePayloads());
    sort($payloadKeys);

    expect($payloadKeys)->toBe($expected);

    // The join route is outside the non-member and owner-control loops below (it is exempt from
    // both, per §10.3's "the invite token is the credential"), asserted to exist here so that
    // renaming the route turns the exemption into a loud failure rather than a silent widening.
    expect(planRouteKeys())->toContain('post /plans/{plan}/join');

    // Wave 1a's ten documented operations over eight paths.
    $waveOne = [
        'post /auth/register',
        'post /auth/login',
        'post /auth/verify-email',
        'post /auth/refresh',
        'post /auth/logout',
        'post /auth/forgot-password',
        'post /auth/reset-password',
        'get /me',
        'patch /me',
        'delete /me',
    ];

    // §10.3's invite preview is reached by people who are members of nothing, so it cannot sit
    // in a non-member-404 matrix: every failure there answers the one InviteNotUsable body
    // instead (§17.2's closing paragraph), covered by tests/Feature/Plans/PreviewInviteTest.php.
    // People, Groups and invitations are not Plan routes and not Wave 1a. Each has its own
    // privacy suite: tests/Feature/People/ListPeopleTest.php, tests/Feature/Groups/* and
    // tests/Feature/Plans/PlanInvitationsTest.php (the invitation routes answer their own one
    // 404 body for every "nothing to answer" case, not PlanNotVisible's).
    $exempt = [
        'get /invites/{token}',
        // The caller's own busy blocks: /me routes name no Plan, and the result set is the
        // caller's own data, so there is nobody for whom it could be a non-member 404.
        'get /me/busy-blocks',
        'put /me/busy-blocks',
        'delete /me/busy-blocks',
        'get /people',
        'get /groups',
        'post /groups',
        'get /groups/{group}',
        'patch /groups/{group}',
        'delete /groups/{group}',
        'post /groups/{group}/members',
        'delete /groups/{group}/members/{user}',
        'get /invitations',
        'post /invitations/{plan}/accept',
        'post /invitations/{plan}/decline',
        // Resending the caller's own verification email: names no Plan, acts only on the
        // caller. Covered by tests/Feature/Auth/ResendVerificationEmailTest.php.
        'post /auth/email/verification-notification',
        // The caller's own profile photo: names no Plan and acts only on the caller's own
        // user_profiles row. Covered by tests/Feature/Me/AvatarTest.php.
        'post /me/avatar',
        'delete /me/avatar',
        // Setting the caller's own first password: names no Plan, acts only on the caller.
        // Covered by tests/Feature/Me/SetPasswordTest.php.
        'post /me/password',
    ];

    // ADR 0008's OAuth routes. Sign-in is a Wave 1a-shaped auth route reached before there is
    // any account; the two identity routes act only on the caller's own oauth_identities rows,
    // scoped by user_id in the use case, so there is no Plan and no other member to refuse.
    // Covered by tests/Feature/Auth/OAuthSignInTest.php and tests/Feature/Me/OAuthIdentitiesTest.php.
    $oauth = [
        'post /auth/oauth/{provider}',
        'get /me/identities',
        'delete /me/identities/{provider}',
    ];

    // The blind spot this closes: planRouteTable() only sees routes under /plans, so a route
    // registered anywhere else under api/v1 would escape every suite built on it silently. Here
    // it cannot - it has to be a Wave 1a row, a Plan row, or an exemption with a reason written
    // beside it.
    $all = array_map(fn (array $row): string => $row[0].' '.$row[1], documentedRoutes());
    sort($all);

    $accounted = [...$waveOne, ...$exempt, ...$oauth, ...planRouteKeys()];
    sort($accounted);

    expect($all)->toBe($accounted);
});

it('declares no route pattern on any Plan route', function (): void {
    $checked = 0;

    foreach (planRouteTable() as [$method, $path, $route]) {
        // Spec §5.1 rejects Route::whereUuid('plan') as a mechanism, not as a preference: the
        // router's own NotFoundHttpException renders pretty-printed and quotes the request
        // path, so one route would answer two different 404 bodies depending on whether the id
        // merely LOOKED like a uuid. Validating the shape inside the repository gives exactly
        // one body.
        //
        // Global patterns are merged into each route's own array by the router when the route
        // table is built, so this also catches a Route::pattern('plan', ...) declared once for
        // the whole application, not only a per-route whereUuid.
        expect($route->wheres)->toBe([], "{$method} {$path} must declare no where()/whereUuid() pattern (§5.1)");

        $checked++;
    }

    expect($checked)->toBe(29);
});

it('answers 404 with the one Plan-not-found body on every Plan route a non-member can reach', function (): void {
    $owner = userWithPassword();
    [$plan, $activeMember, $invite, $message, $suggestion, $invitee] = refusalFixture($owner);

    // A verified account with a profile, signed in through the real endpoint, that has no
    // plan_members row for this Plan or any other. UserFactory's definition sets
    // email_verified_at = now(), though no Plan route is gated on verification any more.
    [, $outsiderAccess] = authenticatedUser();

    $checked = 0;

    foreach (planRouteTable() as [$method, $path]) {
        if (! str_contains($path, '{plan}') || $path === '/plans/{plan}/join') {
            continue;
        }

        $key = $method.' '.$path;

        // Every second parameter names a real row OF THIS PLAN, so non-membership is the only
        // thing that can be causing the refusal. 'reaction' is a literal, valid emoji rather
        // than a row of anything - removeReaction() has no not-found story for it (see
        // PlanMessageRepository::removeReaction()'s own docblock), so it carries no ordering
        // story of its own and planRouteUri() ignores it on every route that does not name it.
        $uri = planRouteUri($path, [
            'plan' => $plan->id,
            'user' => $activeMember->id,
            'invite' => $invite->id,
            'invitee' => $invitee->id,
            'message' => $message->id,
            'reaction' => reactionPathSegment(),
            'suggestion' => $suggestion->id,
        ]);

        $response = withToken($outsiderAccess)->json(strtoupper($method), $uri, planRoutePayload($key, ['user' => $activeMember->id]));

        expect($response->getStatusCode())->toBe(404, "{$key} must answer 404 for a non-member, not 403 and not 200");
        expect($response->getContent())->toBe('{"message":"Plan not found."}', "{$key} must answer the one PlanNotVisible body for a non-member");

        $checked++;
    }

    // Twenty-nine Plan routes, minus `get /plans` and `post /plans` (no {plan} to be a
    // non-member of) and minus `post /plans/{plan}/join` (the exemption above) = twenty-six.
    expect($checked)->toBe(26);
});

it('answers 200, 201 or 204 on the same routes for the Plan owner', function (): void {
    $owner = userWithPassword();

    [, , $ownerAccess] = signIn($owner);

    $checked = 0;

    foreach (planRouteTable() as [$method, $path]) {
        if (! str_contains($path, '{plan}') || $path === '/plans/{plan}/join') {
            continue;
        }

        $key = $method.' '.$path;

        // A fresh Plan per route, because the row for `delete /plans/{plan}` answers 204 and
        // takes the Plan with it, and `post /plans/{plan}/archive` leaves an archived Plan that
        // answers 409 on several of the other rows - every write whose use case checks
        // PlanNotEditable (revoking an invite, removing a member, changing a role, updating
        // the Plan, inviting someone). No count stated: nothing in this file asserts one, and a
        // stated number here would be a comment nobody re-derives the day a route's behaviour
        // changes.
        [$plan, $activeMember, $invite, $message, $suggestion, $invitee] = refusalFixture($owner);

        $uri = planRouteUri($path, [
            'plan' => $plan->id,
            'user' => $activeMember->id,
            'invite' => $invite->id,
            'invitee' => $invitee->id,
            'message' => $message->id,
            'reaction' => reactionPathSegment(),
            'suggestion' => $suggestion->id,
        ]);

        $response = withToken($ownerAccess)->json(strtoupper($method), $uri, planRoutePayload($key, ['user' => $activeMember->id]));

        // Not `not->toBe(404)`: spec §5.4 says every successful Wave 2 answer is 200, 201 or
        // 204, and a 403 or a 422 here would mean the fixture is wrong in a way the suite above
        // cannot see. in_array() inside the expectation follows this wave's own house form for
        // a status drawn from a small fixed set (see the envelope-schema check in
        // tests/Feature/Contract/OpenApiContractTest.php). The owner is also the message's
        // author (refusalFixture()'s own guarantee), which is what lets PATCH/DELETE
        // .../messages/{message} succeed here alongside every role-based route. Reacting and
        // unreacting need no such guarantee - both are open to any active member (see
        // AddReaction's own docblock) and removeReaction() is a no-op success even when
        // nothing matches, so the owner succeeds on both regardless of who reacted.
        expect(in_array($response->getStatusCode(), [200, 201, 204], true))
            ->toBeTrue("{$key} must answer 200, 201 or 204 for the Plan's owner, not {$response->getStatusCode()} - the suite above proves nothing unless this one passes");

        $checked++;
    }

    expect($checked)->toBe(26);
});
