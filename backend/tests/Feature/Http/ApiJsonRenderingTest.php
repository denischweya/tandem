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

it('answers 403 JSON, not a redirect to a missing route, for an unverified user on a verified route', function (): void {
    // EnsureEmailIsVerified redirected a non-JSON request to route('verification.notice'),
    // which does not exist either - the same 500, one middleware later.
    $user = User::factory()->unverified()->hasProfile()->create();

    withToken(bearerFor($user))
        ->post('/api/v1/plans', ['title' => 'Trip'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Your email address is not verified.');

    expect(Plan::count())->toBe(0);
});

it('answers 401 JSON for a garbage bearer token without an Accept header', function (): void {
    withToken('not-a-token')->get('/api/v1/me')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
});
