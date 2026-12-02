<?php

declare(strict_types=1);

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

it('gates no route on email verification, read off the route table', function (): void {
    // Email verification is non-blocking: a new account uses the whole app straight after
    // signing up, and clients show a "Verify your email" reminder instead. This reads Laravel's
    // real route table rather than a hand-written list, so a `verified` middleware added to ANY
    // api/v1 route - not only the Plan routes - reds here. If an action genuinely needs a
    // verified address again, that is a product decision: overturn this test deliberately.
    $gated = [];
    $authenticated = [];
    $seen = 0;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }
        $seen++;

        $key = $route->getName() ?? '(unnamed) '.$route->uri();
        $middleware = $route->gatherMiddleware();

        if (in_array('verified', $middleware, true)) {
            $gated[] = $key;
        }

        if (str_starts_with($route->uri(), 'api/v1/plans')) {
            $authenticated[$key] = in_array('auth:sanctum', $middleware, true);
        }
    }

    // Anti-vacuity: an empty traversal would satisfy the assertion below having checked nothing.
    expect($seen)->toBeGreaterThan(0, 'the prefix filter matched no route under api/v1');

    expect($gated)->toBe([], 'no api/v1 route may carry the `verified` middleware');

    // Every Plan route is authenticated - a universal invariant, kept from the original gate
    // test. A new Plan route forces its key to be added here (the exact-map comparison fails on
    // key count alone).
    expect($authenticated)->toEqual([
        'plans.index' => true,
        'plans.store' => true,
        'plans.show' => true,
        'plans.update' => true,
        'plans.destroy' => true,
        'plans.archive' => true,
        'plans.members.index' => true,
        'plans.members.update' => true,
        'plans.members.destroy' => true,
        'plans.invites.store' => true,
        'plans.invites.sms.store' => true,
        'plans.members.store' => true,
        'plans.invites.index' => true,
        'plans.invites.destroy' => true,
        'plans.invitations.index' => true,
        'plans.invitations.destroy' => true,
        'plans.join' => true,
        'plans.activity.index' => true,
        'plans.messages.index' => true,
        'plans.messages.store' => true,
        'plans.messages.update' => true,
        'plans.messages.destroy' => true,
        'plans.messages.reactions.store' => true,
        'plans.messages.reactions.destroy' => true,
        'plans.availability-searches.store' => true,
        'plans.suggestions.index' => true,
        'plans.suggestions.response.update' => true,
        'plans.suggestions.confirm' => true,
        'plans.event.destroy' => true,
    ], 'every Plan route resolves an actor, including join - plan_invites.accepted_by records who accepted');
});

it('lets an unverified active member read', function (): void {
    $owner = userWithPassword(attributes: ['email_verified_at' => null]);
    $plan = ownedPlan($owner);

    [, , $access] = signIn($owner);

    withToken($access)->getJson('/api/v1/plans')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    withToken($access)->getJson("/api/v1/plans/{$plan->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $plan->id);
});

it('lets an unverified owner create, edit, archive and delete a Plan', function (): void {
    // The owner is the one caller the role checks allow on all four, so a success here can only
    // mean verification is not consulted.
    $owner = userWithPassword(attributes: ['email_verified_at' => null]);
    $plan = ownedPlan($owner);

    [, , $access] = signIn($owner);

    withToken($access)->postJson('/api/v1/plans', ['title' => 'A second Plan', 'timezone' => 'Europe/London'])
        ->assertCreated();

    // PATCH before archive (PATCH on an archived Plan is a 409), DELETE last.
    withToken($access)->patchJson("/api/v1/plans/{$plan->id}", ['title' => 'Renamed'])->assertOk();
    withToken($access)->postJson("/api/v1/plans/{$plan->id}/archive")->assertOk();
    withToken($access)->deleteJson("/api/v1/plans/{$plan->id}")->assertNoContent();

    expect(Plan::query()->count())->toBe(1, 'the second Plan remains');
    expect($owner->refresh()->email_verified_at)->toBeNull('using the app does not verify the address');
});

it('lets a verified owner through all four too', function (): void {
    $owner = userWithPassword();
    $plan = ownedPlan($owner);

    [, , $access] = signIn($owner);

    withToken($access)->postJson('/api/v1/plans', ['title' => 'A second Plan', 'timezone' => 'Europe/London'])
        ->assertCreated();
    withToken($access)->patchJson("/api/v1/plans/{$plan->id}", ['title' => 'Renamed'])->assertOk();
    withToken($access)->postJson("/api/v1/plans/{$plan->id}/archive")->assertOk();
    withToken($access)->deleteJson("/api/v1/plans/{$plan->id}")->assertNoContent();
});
