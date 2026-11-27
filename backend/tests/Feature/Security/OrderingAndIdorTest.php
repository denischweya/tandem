<?php

declare(strict_types=1);

use App\Models\AvailabilitySuggestion;
use App\Models\Plan;
use App\Models\PlanActivity;
use App\Models\PlanInvite;
use App\Models\PlanMember;
use App\Models\PlanMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/**
 * Spec §17.2 suite 3 and spec §17.3's precise-body IDOR rows, in one test, for every Plan route
 * that carries a second path parameter.
 *
 * The property: findVisibleTo() runs FIRST in every use case, so the vague "Plan not found."
 * body is what a non-member sees whatever the second parameter names, and the precise
 * "That person is not a member of this Plan."/"That invite is no longer available." body is
 * only ever reachable by a caller who has already proved they can see the Plan. A use case that
 * resolved the subresource first would turn that precise sentence into a Plan-existence oracle
 * for anyone with a guessed Plan id - §8.1's uniform 404 defeated one layer in, with every
 * individual route still answering 404 and every status-only assertion still green.
 *
 * Both callers in one test, deliberately: the ordering is a statement about the DIFFERENCE
 * between them. Each half alone is satisfiable by an implementation that answers the vague body
 * to everybody, and the half that would catch that is the other one. It is also what makes
 * forgetAuthenticatedUser() load-bearing here - two tokens alternate inside the loop below, and
 * Sanctum's guard caches the resolved user (see forgetAuthenticatedUser()'s own docblock in
 * tests/Pest.php for the measured probe).
 *
 * Derived off substr_count($path, '{') >= 2, so a route that adds a second parameter without an
 * ordering row fails this file rather than being skipped by it.
 *
 * KNOWN OPEN GAP, deliberately not fixed here: no variant below ever names the actor's own id,
 * so every DELETE /plans/{plan}/members/{user} request this file makes takes the RemoveMember
 * branch, never LeavePlan (the controller dispatches on strcasecmp($user, $actor->id)).
 * LeavePlan's own findVisibleTo()-first ordering therefore has zero HTTP coverage in this suite.
 * A self variant would also need its own expectation arm - the owner naming themselves reaches
 * LeavePlan, where canLeave(Owner) is false, so the owner gets 403 with OwnerCannotLeave's body,
 * not a 2xx and not a 404 - so adding it is a deliberate extension of this file, not a drop-in
 * row, and is left to whichever task picks the gap up.
 *
 * WHICH ROWS PROVE THE WRITE, NOT ONLY THE RESPONSE: every row's body is checked, but a body
 * comparison can only prove what produced that body. On `{user}`-from-another-Plan, the PATCH
 * route's 404 is produced by findActiveMemberView()'s OWN, independently plan_id-scoped re-read
 * - not by the write-side guard (activeMemberQuery()'s shared plan_id predicate, also used by
 * findTransferTarget()) holding - so a body comparison alone cannot tell "the write-side guard
 * held" from "the write-side guard failed but the re-read masked it" on that one row. That is
 * why the `{user}`-from-another-Plan variant additionally reads the target's own plan_members
 * row and the plan_activity table directly, below, for BOTH `{user}` routes (DELETE's write has
 * no such re-read to mask behind, so its body already discriminated correctly - the direct read
 * is added there too, for the same property, rather than only where it was missing). The
 * `{invite}`-from-another-Plan row needs no equivalent: RevokeInvite's write has no later
 * plan-scoped re-read standing in front of its response, so its body already proves the guard
 * (confirmed: removing EloquentInviteRepository::findForPlan()'s plan_id predicate flips that
 * row's response itself to 204, with nothing to mask it). Every other row (this Plan, left,
 * removed, non-uuid, unknown uuid) asserts the body only, because none of them has a
 * guard-vs-readback distinction to lose: the row named either does not exist, is not active, or
 * is shaped wrong, and no write is reachable in any of those cases regardless of which guard
 * runs.
 */

/**
 * Every Plan route with a second path parameter, as [method, path, secondParameterName].
 *
 * The throw is the growth guard. A route whose first parameter is not {plan}, or whose extra
 * parameters are not one of the two shapes named below, is a shape this suite's fixture does
 * not know how to build, and the honest answer is to stop rather than to request it with an
 * undecided expectation.
 *
 * DELETE .../messages/{message}/reactions/{reaction} is the first THREE-parameter route this
 * suite has ever carried, and it is admitted as a NAMED exception rather than a general "two
 * extra parameters are fine" widening: {reaction} is not a lookup at all.
 * removeReaction()'s own interface docblock states that a non-matching reaction is a no-op
 * success, not a 404 - there is no PlanReactionNotFound and no precise body for a bad or
 * missing reaction to disclose, so {reaction} carries no ordering story of its own. The
 * property this suite exists to prove - that findVisibleTo() runs before anything about the
 * second parameter is disclosed - is already fully exercised by sweeping {message}, exactly as
 * it is for the other two /messages/{message} routes; {reaction} is therefore held at a
 * constant, valid value (reactionPathSegment()) by the main test below rather than swept as its
 * own dimension. A fourth parameter, or a third one that is not literally named 'reaction', is
 * still unknown ground and still throws.
 *
 * @return list<array{string, string, string}>
 */
function twoParameterRoutes(): array
{
    $rows = [];

    foreach (planRouteTable() as [$method, $path]) {
        if (substr_count($path, '{') < 2) {
            continue;
        }

        preg_match_all('/\{(\w+)\}/', $path, $matches);

        $parameters = $matches[1];

        $isReactionRoute = count($parameters) === 3 && $parameters[2] === 'reaction';

        if (! isset($parameters[0], $parameters[1])
            || $parameters[0] !== 'plan'
            || ! (count($parameters) === 2 || $isReactionRoute)) {
            throw new RuntimeException(
                "Expected [{$path}] to carry exactly two path parameters with {plan} first, or "
                .'three with {reaction} third; found ['.implode(', ', $parameters).'].'
            );
        }

        $rows[] = [$method, $path, $parameters[1]];
    }

    return $rows;
}

/**
 * The exact body each second path parameter's own not-found exception renders.
 *
 * Keyed by parameter name rather than by route, because the body is a property of the
 * subresource: every route that resolves a {user} answers PlanMemberNotFound, every route that
 * resolves an {invite} answers PlanInviteNotFound, every route that resolves a {message}
 * answers PlanMessageNotFound. A route whose second parameter is none of the three fails the
 * completeness check in the suite below by name.
 *
 * @return array<string, string>
 */
function subresourceRefusalBodies(): array
{
    return [
        'user' => '{"message":"That person is not a member of this Plan."}',
        'invite' => '{"message":"That invite is no longer available."}',
        'invitee' => '{"message":"That invitation is no longer available."}',
        'message' => '{"message":"That message is no longer available."}',
        'suggestion' => '{"message":"That suggestion is no longer available."}',
    ];
}

/**
 * The second-parameter values this suite probes, for a given parameter name.
 *
 * `a real row of this Plan` is first and is the positive control: the non-member must still get
 * the vague 404, and the owner must SUCCEED. Without it, a fixture whose second parameter named
 * nothing would answer 404 to both callers on every row and the suite would pass with the
 * visibility check deleted.
 *
 * §17.2's "nothing at all" is `an unknown uuid`, not an absent path segment: an absent {user}
 * makes the request /api/v1/plans/<id>/members, which matches a different registered route, and
 * the answer comes from the router rather than from findVisibleTo().
 *
 * @return list<string>
 */
function orderingVariants(string $parameter): array
{
    $common = [
        'a real row of this Plan',
        'a real row of another Plan',
        'a non-uuid',
        'an unknown uuid',
    ];

    // §17.3: a {user} whose plan_members row is `left` or `removed` is 404 PlanMemberNotFound -
    // the row exists, and it does not grant access. {invite} has no analogous state in this
    // suite's variant set.
    return $parameter === 'user'
        ? [...$common, 'a left member of this Plan', 'a removed member of this Plan']
        : $common;
}

/**
 * One active Plan with every second-parameter shape this suite needs seeded against it.
 *
 * A fresh one per variant, because the owner's `a real row of this Plan` request succeeds and
 * mutates - PATCH .../members/{user} changes a role, and DELETE removes or revokes a row - so a
 * shared Plan would make the suite order-dependent.
 *
 * The left and removed members arrive through PlanMemberFactory's own states rather than
 * through member(), which hardcodes MemberStatus::Active and takes no status - and through the
 * factory rather than PlanMember::create(), because PlanMember is $guarded = ['*'] and a direct
 * ::create() throws MassAssignmentException. They are built with User::factory()->hasProfile()
 * rather than userWithPassword() because they never sign in; hasProfile() is not optional
 * decoration, for the reason userWithPassword()'s own docblock in tests/Pest.php records.
 *
 * $message is refusalFixture()'s own, authored by $owner - its own docblock states the
 * guarantee this suite needs: the owner's `a real row of this Plan` request against
 * PATCH/DELETE .../messages/{message} must succeed, and only the message's author may.
 *
 * @return array{Plan, User, PlanInvite, User, User, PlanMessage, AvailabilitySuggestion, User}
 */
function orderingPlan(User $owner): array
{
    [$plan, $activeMember, $invite, $message, $suggestion, $invitee] = refusalFixture($owner);

    $leftMember = User::factory()->hasProfile()->create();
    PlanMember::factory()->left()->create([
        'plan_id' => $plan->id,
        'user_id' => $leftMember->id,
    ]);

    $removedMember = User::factory()->hasProfile()->create();
    PlanMember::factory()->removed()->create([
        'plan_id' => $plan->id,
        'user_id' => $removedMember->id,
    ]);

    return [$plan, $activeMember, $invite, $leftMember, $removedMember, $message, $suggestion, $invitee];
}

it('covers every Plan route with a second path parameter', function (): void {
    // Spec §8's two-parameter routes, plus the chat feature's own edit/delete-message routes
    // and its two reaction routes - add-reaction is its own ordinary {message} row, and
    // remove-reaction is the one THREE-parameter row (see twoParameterRoutes()'s own docblock
    // for why {reaction} does not add an eighth, separately-swept dimension), sorted ascending.
    $expected = [
        'delete /plans/{plan}/invitations/{invitee}',
        'delete /plans/{plan}/invites/{invite}',
        'delete /plans/{plan}/members/{user}',
        'delete /plans/{plan}/messages/{message}',
        'delete /plans/{plan}/messages/{message}/reactions/{reaction}',
        'patch /plans/{plan}/members/{user}',
        'patch /plans/{plan}/messages/{message}',
        'post /plans/{plan}/messages/{message}/reactions',
        'post /plans/{plan}/suggestions/{suggestion}/confirm',
        'put /plans/{plan}/suggestions/{suggestion}/response',
    ];

    $keys = array_map(fn (array $row): string => $row[0].' '.$row[1], twoParameterRoutes());
    sort($keys);

    // Both directions, plus the count that an emptied derivation cannot satisfy. $expected is
    // a literal in this file and $keys is derived from the route table, so adding a route with
    // a second parameter fails here until an ordering row is decided for it.
    expect($keys)->toBe($expected);
    expect($keys)->toHaveCount(10);

    // The variant lists are pinned by value, not merely probed for the positive control. A set
    // with no pin on its membership can be edited - e.g. a duplicate 'a non-uuid' standing in
    // for 'a real row of another Plan' - while every grand total below it stays satisfied,
    // because the totals count entries, not which ones they are.
    expect(orderingVariants('user'))->toBe([
        'a real row of this Plan',
        'a real row of another Plan',
        'a non-uuid',
        'an unknown uuid',
        'a left member of this Plan',
        'a removed member of this Plan',
    ]);
    // {invitee} (the pending direct invitations route) takes the common four: its row is an
    // `invited` plan_members row, and the dataset in PendingInvitationsTest covers the
    // active, left and other-Plan cases against its own body.
    expect(orderingVariants('invitee'))->toBe([
        'a real row of this Plan',
        'a real row of another Plan',
        'a non-uuid',
        'an unknown uuid',
    ]);
    expect(orderingVariants('invite'))->toBe([
        'a real row of this Plan',
        'a real row of another Plan',
        'a non-uuid',
        'an unknown uuid',
    ]);
    // {message} has no analogous "left" or "removed" state - a plan_message row is either
    // there or soft-deleted, and a soft-deleted one already answers through 'an unknown uuid's
    // own reasoning (listForPlan() excludes it, and find() treats it as gone) rather than
    // needing its own variant.
    expect(orderingVariants('message'))->toBe([
        'a real row of this Plan',
        'a real row of another Plan',
        'a non-uuid',
        'an unknown uuid',
    ]);
    // {suggestion}'s "stale" state - a suggestion of a search a newer search replaced - is
    // covered by the scheduling suite itself; here it answers like 'an unknown uuid'.
    expect(orderingVariants('suggestion'))->toBe([
        'a real row of this Plan',
        'a real row of another Plan',
        'a non-uuid',
        'an unknown uuid',
    ]);

    $checked = 0;

    foreach (twoParameterRoutes() as [$method, $path, $parameter]) {
        expect(array_key_exists($parameter, subresourceRefusalBodies()))
            ->toBeTrue("{$method} {$path} has the second path parameter [{$parameter}], which has no body in subresourceRefusalBodies()");

        // Not merely "non-empty": the positive control is the one variant whose absence would
        // make every row below a 404 for both callers, and the whole suite vacuous.
        expect(orderingVariants($parameter))->toContain('a real row of this Plan');

        $checked++;
    }

    expect($checked)->toBe(10);
});

it('answers the vague body to a non-member and the precise body to a member who can see the Plan', function (): void {
    $vague = '{"message":"Plan not found."}';

    $owner = userWithPassword();
    [, , $ownerAccess] = signIn($owner);

    // A verified, signed-in account with no plan_members row anywhere.
    [, $outsiderAccess] = authenticatedUser();

    // A second Plan, so "a real row of another Plan" names rows that genuinely exist.
    // $strangerPlan is kept (not discarded) so the cross-Plan state check below can read the
    // target's own plan_members row back by its real (plan_id, user_id) pair.
    $strangerOwner = userWithPassword();
    [$strangerPlan, $otherMember, $otherInvite, $otherMessage, $otherSuggestion, $otherInvitee] = refusalFixture($strangerOwner);

    $variantsChecked = 0;
    $requestsMade = 0;

    foreach (twoParameterRoutes() as [$method, $path, $parameter]) {
        $key = $method.' '.$path;
        $precise = subresourceRefusalBodies()[$parameter];

        foreach (orderingVariants($parameter) as $variant) {
            [$plan, $activeMember, $invite, $leftMember, $removedMember, $message, $suggestion, $invitee] = orderingPlan($owner);

            // A match per PARAMETER inside each variant arm, not a two-way ternary: {message}
            // added a third subresource, and $parameter === 'user' ? a : b can only ever name
            // two.
            $value = match ($variant) {
                'a real row of this Plan' => match ($parameter) {
                    'user' => $activeMember->id,
                    'invite' => $invite->id,
                    'invitee' => $invitee->id,
                    'message' => $message->id,
                    'suggestion' => $suggestion->id,
                    default => throw new RuntimeException("Unknown parameter [{$parameter}] for [{$key}]."),
                },
                'a real row of another Plan' => match ($parameter) {
                    'user' => $otherMember->id,
                    'invite' => $otherInvite->id,
                    'invitee' => $otherInvitee->id,
                    'message' => $otherMessage->id,
                    'suggestion' => $otherSuggestion->id,
                    default => throw new RuntimeException("Unknown parameter [{$parameter}] for [{$key}]."),
                },
                'a left member of this Plan' => $leftMember->id,
                'a removed member of this Plan' => $removedMember->id,
                'a non-uuid' => 'not-a-uuid',
                'an unknown uuid' => '019a0b7e-7c2a-7f3e-8b10-2f6c4d5e6a7b',
                default => throw new RuntimeException("Unknown ordering variant [{$variant}]."),
            };

            // 'reaction' is harmless on every route except the one DELETE route that names it
            // (planRouteUri()'s own docblock) - held constant rather than swept, for the
            // reason twoParameterRoutes()'s own docblock gives: {reaction} has no ordering
            // story of its own for this suite to distinguish.
            $uri = planRouteUri($path, ['plan' => $plan->id, $parameter => $value, 'reaction' => reactionPathSegment()]);
            $payload = planRoutePayload($key);

            // T33-1 (round 1 fix): captured BEFORE either request, for the one variant whose
            // body cannot discriminate "the write-side guard held" from "it failed but a
            // downstream read masked it" (see this file's top docblock). Reading the row
            // directly, rather than through the application's own plan-scoped re-read, is what
            // makes the discrimination possible: forceFill()+save() persists before any later
            // read can stand in front of it.
            $crossPlanMemberBefore = $parameter === 'user' && $variant === 'a real row of another Plan'
                ? PlanMember::query()->where('plan_id', $strangerPlan->id)->where('user_id', $otherMember->id)->first()
                : null;

            // The non-member. Byte-exact against the vague body, which subsumes "never the
            // precise body": if the content IS this, it is not the other. A companion
            // ->not->toBe() would be strictly redundant.
            forgetAuthenticatedUser();
            $outsiderResponse = withToken($outsiderAccess)->json(strtoupper($method), $uri, $payload);
            $requestsMade++;

            expect([$outsiderResponse->getStatusCode(), $outsiderResponse->getContent()])
                ->toBe([404, $vague], "{$key} with {$variant} as the {$parameter} must answer the vague PlanNotVisible body to a non-member, never the precise one (§5.2)");

            // The Plan's owner, same route, same second-parameter value.
            forgetAuthenticatedUser();
            $ownerResponse = withToken($ownerAccess)->json(strtoupper($method), $uri, $payload);
            $requestsMade++;

            if ($variant === 'a real row of this Plan') {
                // The positive control. If this fails, the fixture's second parameter is not
                // naming what it claims to, and every vague-body assertion above is passing
                // for the wrong reason.
                expect(in_array($ownerResponse->getStatusCode(), [200, 201, 204], true))
                    ->toBeTrue("{$key} with {$variant} as the {$parameter} must succeed for the Plan's owner, and spec §5.4 says that is 200, 201 or 204 - got {$ownerResponse->getStatusCode()}");
            } else {
                expect([$ownerResponse->getStatusCode(), $ownerResponse->getContent()])
                    ->toBe([404, $precise], "{$key} with {$variant} as the {$parameter} must answer the precise subresource body to the Plan's owner (§5.2)");
            }

            if ($crossPlanMemberBefore !== null) {
                // T33-1: the state assertion the body comparison above cannot make, for the
                // reason stated beside $crossPlanMemberBefore's capture and in this file's top
                // docblock. A fresh read, not the one in memory - RefreshDatabase runs this
                // whole test in one transaction, so a fresh query sees the HTTP requests' own
                // writes, including one the application's own response might not disclose.
                $crossPlanMemberAfter = PlanMember::query()->find($crossPlanMemberBefore->id);

                if ($crossPlanMemberAfter === null) {
                    throw new RuntimeException(
                        "{$key} with {$variant} as the {$parameter}: the cross-Plan target's plan_members row disappeared, which no code path in this repository does."
                    );
                }

                expect([$crossPlanMemberAfter->role, $crossPlanMemberAfter->status])
                    ->toBe([$crossPlanMemberBefore->role, $crossPlanMemberBefore->status], "{$key} with {$variant} as the {$parameter} must leave another Plan's member row untouched - the response body cannot prove this on its own (T33-1)");

                expect(PlanActivity::query()->where('subject_id', $otherMember->id)->count())
                    ->toBe(0, "{$key} with {$variant} as the {$parameter} must write no plan_activity row for a user who is not this Plan's member");
            }

            $variantsChecked++;
        }
    }

    // Two {user} routes at six variants each, one {invite} route at four, one {invitee} route
    // at four, plus four {message} routes at four each (edit, delete, and the chat feature's
    // own add-reaction and remove-reaction routes): 12 + 4 + 4 + 16 = 36 variants, each probed
    // by both callers, so 72 requests. Plus the scheduling sub-project's two {suggestion} routes
    // at four each: 44 and 88. A derivation that matched no routes fails here rather than
    // passing green with nothing asserted.
    expect($variantsChecked)->toBe(44);
    expect($requestsMade)->toBe(88);
});
