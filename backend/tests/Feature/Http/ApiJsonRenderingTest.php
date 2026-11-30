<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\call;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/*
 * Every api/* response is JSON, whatever the Accept header says. Before ForceJsonResponses, a
 * request without `Accept: application/json` to an auth:sanctum route was a 500: Authenticate
 * computed the framework's default guest redirect, route('login'), which this API does not
 * define. These tests send no Accept header at all (get()/post(), not getJson()/postJson()),
 * and one sends a browser's.
 */

it('answers 401 JSON to an unauthenticated request with no Accept header', function (): void {
    get('/api/v1/me')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson(['message' => 'Unauthenticated.']);
});

it('answers 401 JSON to a browser-style Accept header', function (): void {
    get('/api/v1/plans', ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'])
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
});

it('answers 422 JSON with field errors, not a redirect, without an Accept header', function (): void {
    post('/api/v1/auth/login', [])
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('email')
        ->assertJsonValidationErrorFor('password');
});

it('answers 404 JSON for an unknown api route without an Accept header', function (): void {
    get('/api/v1/does-not-exist')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/json');
});

it('answers 405 JSON for a wrong method without an Accept header', function (): void {
    call('DELETE', '/api/v1/auth/login')
        ->assertStatus(405)
        ->assertHeader('Content-Type', 'application/json');
});

it('lets an unverified user write without an Accept header - no route is gated on verification', function (): void {
    // This case used to pin EnsureEmailIsVerified's 403 for a non-JSON client. Verification no
    // longer gates any route, so the same request now succeeds.
    $user = User::factory()->unverified()->hasProfile()->create();

    withToken(bearerFor($user))
        ->post('/api/v1/plans', ['title' => 'Trip', 'timezone' => 'Europe/London'])
        ->assertCreated()
        ->assertHeader('Content-Type', 'application/json');

    expect(Plan::count())->toBe(1);
});

it('answers 401 JSON for a garbage bearer token without an Accept header', function (): void {
    withToken('not-a-token')->get('/api/v1/me')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
});
