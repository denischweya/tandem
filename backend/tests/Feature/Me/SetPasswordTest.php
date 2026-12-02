<?php

declare(strict_types=1);

use App\Infrastructure\Auth\UnusablePasswordHash;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

use function Pest\Laravel\postJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Mail::fake();
});

/**
 * Registers with an email and a name only, through the real endpoint, and returns the access
 * and refresh tokens that registration issued - the only credentials such an account has.
 *
 * @return array{string, string}
 */
function registerWithoutPassword(string $email = 'ada@example.test'): array
{
    $payload = validRegistration(['email' => $email]);
    unset($payload['password']);

    $data = postJson('/api/v1/auth/register', $payload)->assertCreated()->json('data');

    if (! is_array($data) || ! is_string($data['access_token'] ?? null) || ! is_string($data['refresh_token'] ?? null)) {
        throw new RuntimeException('Registration did not return a session.');
    }

    return [$data['access_token'], $data['refresh_token']];
}

it('sets the first password with the session registration issued, and that password then signs in', function (): void {
    [$access, $refresh] = registerWithoutPassword();

    withToken($access)->postJson('/api/v1/me/password', ['password' => 'correct horse battery staple'])
        ->assertOk()
        ->assertJsonPath('data.email', 'ada@example.test')
        ->assertJsonPath('data.has_password', true);

    $user = User::sole();
    expect(Hash::check('correct horse battery staple', $user->password_hash))->toBeTrue();

    postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'correct horse battery staple'])
        ->assertOk();

    // The session that set it is still good: nothing was replaced, so nothing is revoked.
    postJson('/api/v1/auth/refresh', ['refresh_token' => $refresh])->assertOk();
});

it('sets a first password for an account created through Google or Apple', function (): void {
    $user = User::factory()->hasProfile()->create(['password_hash' => UnusablePasswordHash::value()]);
    $access = $user->createToken('test')->plainTextToken;

    withToken($access)->postJson('/api/v1/me/password', ['password' => 'correct horse battery staple'])
        ->assertOk()
        ->assertJsonPath('data.has_password', true);

    expect($user->refresh()->hasPassword())->toBeTrue();
});

it('refuses to replace a password that is already set', function (): void {
    $user = userWithPassword('the original password');
    [, , $access] = signIn($user, 'the original password');

    withToken($access)->postJson('/api/v1/me/password', ['password' => 'an attacker chosen password'])
        ->assertStatus(409)
        ->assertExactJson([
            'message' => 'This account already has a password. Use "Forgot password" to change it.',
            'code' => 'password_already_set',
        ]);

    expect(Hash::check('the original password', $user->refresh()->password_hash))->toBeTrue();
});

it('refuses a second call once the first has set a password', function (): void {
    [$access] = registerWithoutPassword();

    withToken($access)->postJson('/api/v1/me/password', ['password' => 'correct horse battery staple'])->assertOk();
    withToken($access)->postJson('/api/v1/me/password', ['password' => 'a different password'])->assertStatus(409);

    expect(Hash::check('correct horse battery staple', User::sole()->password_hash))->toBeTrue();
});

it('cannot be called without a session, so nobody can set a password on a pending account they do not hold', function (): void {
    registerWithoutPassword();

    // Naming the account in the body gets nowhere: there is no such parameter, and no session.
    postJson('/api/v1/me/password', ['email' => 'ada@example.test', 'password' => 'an attacker chosen password'])
        ->assertStatus(401);

    expect(User::sole()->hasPassword())->toBeFalse();
});

it('only ever sets the caller\'s own password', function (): void {
    registerWithoutPassword('ada@example.test');
    [$graceAccess] = registerWithoutPassword('grace@example.test');

    withToken($graceAccess)->postJson('/api/v1/me/password', [
        'email' => 'ada@example.test',
        'password' => 'correct horse battery staple',
    ])->assertOk()->assertJsonPath('data.email', 'grace@example.test');

    expect(User::query()->where('email', 'ada@example.test')->sole()->hasPassword())->toBeFalse();
    expect(User::query()->where('email', 'grace@example.test')->sole()->hasPassword())->toBeTrue();
});

it('applies the same length rule as registration and reset', function (mixed $password): void {
    [$access] = registerWithoutPassword();

    withToken($access)->postJson('/api/v1/me/password', ['password' => $password])
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('password');

    expect(User::sole()->hasPassword())->toBeFalse();
})->with([
    'missing' => null,
    'empty' => '',
    'seven characters' => 'seven77',
]);

it('lets the real owner take a squatted passwordless account back with a reset, ending the squatter\'s session', function (): void {
    // Someone registers an address that is not theirs and holds the session registration
    // issued. The owner proves the address through forgot-password: every session dies and
    // the password is the owner's.
    [$squatterAccess, $squatterRefresh] = registerWithoutPassword();
    withToken($squatterAccess)->postJson('/api/v1/me/password', ['password' => 'the squatter password'])->assertOk();

    $token = requestReset(User::sole());
    postJson('/api/v1/auth/reset-password', [
        'token' => $token,
        'email' => 'ada@example.test',
        'password' => 'the owner password',
    ])->assertNoContent();

    postJson('/api/v1/auth/refresh', ['refresh_token' => $squatterRefresh])->assertStatus(401);
    postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'the squatter password'])->assertStatus(401);
    postJson('/api/v1/auth/login', ['email' => 'ada@example.test', 'password' => 'the owner password'])->assertOk();
});
