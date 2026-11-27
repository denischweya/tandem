<?php

declare(strict_types=1);

use App\Models\OAuthIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOAuthProviders;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    FakeOAuthProviders::install();
});

/**
 * Signs in through Google, the way an OAuth-only user does, and returns [user, access token].
 *
 * @return array{User, string}
 */
function oauthOnlyUser(): array
{
    $access = postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertOk()
        ->json('data.access_token');

    forgetAuthenticatedUser();

    return [User::query()->sole(), is_string($access) ? $access : ''];
}

function linkApple(User $user): void
{
    OAuthIdentity::factory()->create([
        'user_id' => $user->id,
        'provider' => 'apple',
        'subject' => 'apple-subject',
        'email' => 'relay@privaterelay.appleid.com',
    ]);
}

it('lists the caller\'s linked providers, and says an only way in cannot be unlinked', function (): void {
    [, $access] = oauthOnlyUser();

    $response = withToken($access)->getJson('/api/v1/me/identities')->assertOk();

    expect($response->json('data'))->toHaveCount(1);
    $response->assertJsonPath('data.0.provider', 'google')
        ->assertJsonPath('data.0.email', 'ada@gmail.test')
        ->assertJsonPath('data.0.can_unlink', false);

    $item = $response->json('data.0');
    expect(is_array($item) ? array_keys($item) : [])->toBe(['provider', 'email', 'linked_at', 'can_unlink']);
});

it('lists nothing for a password account and never another user\'s identities', function (): void {
    oauthOnlyUser();
    [, , $access] = signIn();

    withToken($access)->getJson('/api/v1/me/identities')->assertOk()->assertExactJson(['data' => []]);
});

it('refuses to unlink an OAuth-only account\'s only identity', function (): void {
    [$user, $access] = oauthOnlyUser();

    withToken($access)->deleteJson('/api/v1/me/identities/google')
        ->assertConflict()
        ->assertExactJson([
            'message' => 'This is the only way to sign in to your account. Set a password or link another account first.',
            'code' => 'oauth_last_sign_in_method',
        ]);

    expect($user->oauthIdentities()->count())->toBe(1);
});

it('unlinks one of two identities on an OAuth-only account', function (): void {
    [$user, $access] = oauthOnlyUser();
    linkApple($user);

    withToken($access)->getJson('/api/v1/me/identities')
        ->assertJsonPath('data.0.can_unlink', true)
        ->assertJsonPath('data.1.can_unlink', true);

    withToken($access)->deleteJson('/api/v1/me/identities/apple')->assertNoContent();

    expect($user->oauthIdentities()->pluck('provider')->all())->toBe(['google']);

    // And now the remaining one is the only way in.
    withToken($access)->deleteJson('/api/v1/me/identities/google')->assertConflict();
});

it('unlinks the only identity of an account that has a password', function (): void {
    [$user, , $access] = signIn(userWithPassword(attributes: ['email' => 'ada@gmail.test', 'email_verified_at' => now()]));
    forgetAuthenticatedUser();

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])->assertOk();
    forgetAuthenticatedUser();

    withToken($access)->getJson('/api/v1/me/identities')->assertJsonPath('data.0.can_unlink', true);
    withToken($access)->deleteJson('/api/v1/me/identities/google')->assertNoContent();

    expect($user->oauthIdentities()->count())->toBe(0);

    // The provider account is free again: the next Google sign-in links afresh by email.
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertOk()
        ->assertJsonPath('data.user.id', $user->id);
});

it('answers 404 for a provider that is not linked, or not a provider', function (string $provider): void {
    [, , $access] = signIn();

    withToken($access)->deleteJson('/api/v1/me/identities/'.$provider)
        ->assertNotFound()
        ->assertExactJson(['message' => 'That account is not linked.']);
})->with(['apple', 'google', 'facebook']);

it('requires authentication for both routes', function (): void {
    getJson('/api/v1/me/identities')->assertUnauthorized();
    deleteJson('/api/v1/me/identities/google')->assertUnauthorized();
});

it('removes every identity when the account is deleted, so the provider cannot sign back in', function (): void {
    [$user, $access] = oauthOnlyUser();
    linkApple($user);

    withToken($access)->deleteJson('/api/v1/me')->assertNoContent();
    forgetAuthenticatedUser();

    expect(OAuthIdentity::query()->count())->toBe(0);

    // The address still belongs to the soft-deleted account during its grace window, so the
    // same Google account is refused rather than signed in or given a second account.
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertConflict()
        ->assertJsonPath('code', 'oauth_account_unavailable');

    expect(User::withTrashed()->count())->toBe(1);
});
