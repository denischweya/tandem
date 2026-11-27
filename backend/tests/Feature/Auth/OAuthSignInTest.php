<?php

declare(strict_types=1);

use App\Infrastructure\Auth\UnusablePasswordHash;
use App\Models\Device;
use App\Models\OAuthIdentity;
use App\Models\OutboxEvent;
use App\Models\PersonalAccessToken;
use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeOAuthProviders;

use function Pest\Laravel\postJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    FakeOAuthProviders::install();
});

const OAUTH_REFUSED = ['message' => 'The sign-in could not be verified. Please try again.', 'code' => 'oauth_token_invalid'];

// ---------------------------------------------------------------------------------------------
// Google: first sign-in, return visit, linking
// ---------------------------------------------------------------------------------------------

it('creates a verified account on a first Google sign-in and returns the login token pair', function (): void {
    $response = postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(),
        'timezone' => 'Europe/London',
        'locale' => 'en-GB',
    ])->assertOk();

    // The same shape as POST /auth/login - see LoginTest's first case.
    $response->assertJsonStructure([
        'data' => [
            'access_token',
            'access_token_expires_at',
            'refresh_token',
            'refresh_token_expires_at',
            'user' => ['id', 'email', 'email_verified', 'display_name', 'timezone', 'locale'],
        ],
    ]);

    $response->assertJsonPath('data.user.email', 'ada@gmail.test')
        ->assertJsonPath('data.user.email_verified', true)
        ->assertJsonPath('data.user.display_name', 'Ada Lovelace')
        ->assertJsonPath('data.user.timezone', 'Europe/London')
        ->assertJsonPath('data.user.locale', 'en-GB');

    $user = User::query()->sole();
    expect(UnusablePasswordHash::isUnusable($user->password_hash))->toBeTrue();

    $identity = OAuthIdentity::query()->sole();
    expect($identity->user_id)->toBe($user->id)
        ->and($identity->provider)->toBe('google')
        ->and($identity->subject)->toBe('110169484474386276334')
        ->and($identity->email)->toBe('ada@gmail.test');

    // No verification email for an address Google already verified.
    expect(OutboxEvent::query()->where('event_type', 'user.registered')->count())->toBe(0);

    $token = $response->json('data.access_token');
    withToken(is_string($token) ? $token : '')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
});

it('signs a returning Google user in to the same account by subject, even after the email changed', function (): void {
    $first = postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])->assertOk();

    $second = postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(['email' => 'ada.new@gmail.test']),
    ])->assertOk();

    expect($second->json('data.user.id'))->toBe($first->json('data.user.id'));
    expect(User::query()->count())->toBe(1);

    // The account's email is the user's own; the identity row tracks the provider's latest.
    $second->assertJsonPath('data.user.email', 'ada@gmail.test');
    expect(OAuthIdentity::query()->sole()->email)->toBe('ada.new@gmail.test');
    expect(OAuthIdentity::query()->sole()->last_used_at)->not->toBeNull();
});

it('links to an existing verified account when Google says the email is verified', function (): void {
    $user = userWithPassword(attributes: ['email' => 'ada@gmail.test', 'email_verified_at' => now()]);
    $passwordHash = $user->password_hash;

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertOk()
        ->assertJsonPath('data.user.id', $user->id);

    expect(User::query()->count())->toBe(1);
    expect(OAuthIdentity::query()->sole()->user_id)->toBe($user->id);

    // A verified account keeps its password: both ways in now work.
    expect($user->refresh()->password_hash)->toBe($passwordHash);
    postJson('/api/v1/auth/login', ['email' => 'ada@gmail.test', 'password' => 'correct horse battery staple'])->assertOk();
});

it('takes over an unverified account on a verified link, voiding its password and sessions', function (): void {
    // The pre-hijacking attack: someone registered the victim's address and is waiting. The
    // victim's Google sign-in must not walk into an account whose password the squatter knows.
    [$squatted, , $squatterAccess] = signIn(userWithPassword(attributes: ['email' => 'ada@gmail.test', 'email_verified_at' => null]));

    forgetAuthenticatedUser();

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertOk()
        ->assertJsonPath('data.user.id', $squatted->id)
        ->assertJsonPath('data.user.email_verified', true);

    $squatted->refresh();
    expect(UnusablePasswordHash::isUnusable($squatted->password_hash))->toBeTrue();

    // The squatter's password no longer signs in, and their sessions are gone.
    postJson('/api/v1/auth/login', ['email' => 'ada@gmail.test', 'password' => 'correct horse battery staple'])->assertUnauthorized();
    expect(RefreshToken::query()->where('user_id', $squatted->id)->whereNull('revoked_at')->count())->toBe(1);

    forgetAuthenticatedUser();
    withToken($squatterAccess)->getJson('/api/v1/me')->assertUnauthorized();
});

it('refuses to link when Google does not verify an email that an account already uses', function (): void {
    $user = userWithPassword(attributes: ['email' => 'ada@gmail.test', 'email_verified_at' => now()]);

    postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(['email_verified' => false]),
    ])->assertConflict()->assertExactJson([
        'message' => 'An account already uses this email address. Sign in with your password, then link this provider from your settings.',
        'code' => 'oauth_email_unverified',
    ]);

    expect(OAuthIdentity::query()->count())->toBe(0);
    expect(User::query()->count())->toBe(1);
    expect($user->refresh()->oauthIdentities()->count())->toBe(0);
});

it('treats a missing or non-boolean email_verified as unverified', function (mixed $claim): void {
    userWithPassword(attributes: ['email' => 'ada@gmail.test']);

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken(['email_verified' => $claim])])
        ->assertConflict()
        ->assertJsonPath('code', 'oauth_email_unverified');
})->with([
    'absent' => [FakeOAuthProviders::ABSENT],
    'null' => [null],
    'the string "yes"' => ['yes'],
    'the integer 1' => [1],
]);

it('creates an unverified account, and sends the verification email, for an unverified email nobody uses', function (): void {
    postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(['email_verified' => false, 'email' => 'grace@example.test']),
    ])->assertOk()
        ->assertJsonPath('data.user.email', 'grace@example.test')
        ->assertJsonPath('data.user.email_verified', false);

    expect(OutboxEvent::query()->where('event_type', 'user.registered')->count())->toBe(1);
});

it('lowercases the provider email before looking it up', function (): void {
    $user = userWithPassword(attributes: ['email' => 'ada@gmail.test', 'email_verified_at' => now()]);

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken(['email' => 'Ada@Gmail.TEST'])])
        ->assertOk()
        ->assertJsonPath('data.user.id', $user->id);
});

it('falls back to the given and family names, then to the address, for a display name', function (): void {
    postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(['name' => null, 'given_name' => 'Grace', 'family_name' => 'Hopper', 'email' => 'grace@example.test']),
    ])->assertOk()->assertJsonPath('data.user.display_name', 'Grace Hopper');

    postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(['sub' => '2', 'name' => null, 'given_name' => null, 'family_name' => null, 'email' => 'katherine@example.test']),
    ])->assertOk()->assertJsonPath('data.user.display_name', 'katherine')
        ->assertJsonPath('data.user.timezone', 'UTC')
        ->assertJsonPath('data.user.locale', 'en');
});

it('records the device like password login does', function (): void {
    postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(),
        'install_id' => 'install-123',
        'platform' => 'android',
    ])->assertOk();

    $device = Device::query()->sole();
    expect($device->install_id)->toBe('install-123')->and($device->platform)->toBe('android');
    expect(RefreshToken::query()->sole()->device_id)->toBe($device->id);
});

it('accepts a token minted for any configured client ID, including the web client an Android sign-in uses', function (): void {
    postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(['aud' => FakeOAuthProviders::GOOGLE_WEB_CLIENT_ID, 'iss' => 'accounts.google.com']),
    ])->assertOk();
});

it('accepts a Google token bound to a nonce when the raw nonce is sent, and refuses it when none is', function (): void {
    $token = FakeOAuthProviders::googleToken(['nonce' => 'raw-google-nonce']);

    postJson('/api/v1/auth/oauth/google', ['id_token' => $token])->assertUnauthorized()->assertExactJson(OAUTH_REFUSED);
    postJson('/api/v1/auth/oauth/google', ['id_token' => $token, 'nonce' => 'raw-google-nonce'])->assertOk();
});

// ---------------------------------------------------------------------------------------------
// Apple: first-authorization name, private relay, nonce
// ---------------------------------------------------------------------------------------------

it('persists Apple\'s first-authorization name and treats a private relay address as a verified email', function (): void {
    $response = postJson('/api/v1/auth/oauth/apple', [
        'id_token' => FakeOAuthProviders::appleToken('raw-nonce-1'),
        'nonce' => 'raw-nonce-1',
        'given_name' => 'Ada',
        'family_name' => 'Lovelace',
        'install_id' => 'iphone-1',
        'platform' => 'ios',
    ])->assertOk();

    $response->assertJsonPath('data.user.display_name', 'Ada Lovelace')
        ->assertJsonPath('data.user.email', 'x7k2p9qz4m@privaterelay.appleid.com')
        ->assertJsonPath('data.user.email_verified', true);

    // Apple never sends the name again, and a later sign-in without one keeps it.
    $again = postJson('/api/v1/auth/oauth/apple', [
        'id_token' => FakeOAuthProviders::appleToken('raw-nonce-2'),
        'nonce' => 'raw-nonce-2',
    ])->assertOk();

    expect($again->json('data.user.id'))->toBe($response->json('data.user.id'));
    $again->assertJsonPath('data.user.display_name', 'Ada Lovelace');
});

it('does not use a relay address\'s random local part as a display name', function (): void {
    postJson('/api/v1/auth/oauth/apple', [
        'id_token' => FakeOAuthProviders::appleToken('n'),
        'nonce' => 'n',
        'given_name' => null,
        'family_name' => null,
    ])->assertOk()->assertJsonPath('data.user.display_name', 'Tandem member');
});

it('signs a returning Apple user in when the token carries no email', function (): void {
    postJson('/api/v1/auth/oauth/apple', ['id_token' => FakeOAuthProviders::appleToken('a'), 'nonce' => 'a'])->assertOk();

    postJson('/api/v1/auth/oauth/apple', [
        'id_token' => FakeOAuthProviders::appleToken('b', ['email' => FakeOAuthProviders::ABSENT, 'email_verified' => FakeOAuthProviders::ABSENT, 'is_private_email' => FakeOAuthProviders::ABSENT]),
        'nonce' => 'b',
    ])->assertOk();

    expect(User::query()->count())->toBe(1);
});

it('refuses an Apple token without the raw nonce, or with the wrong one, or with an unhashed claim', function (array $payload): void {
    postJson('/api/v1/auth/oauth/apple', $payload)->assertUnauthorized()->assertExactJson(OAUTH_REFUSED);

    expect(User::query()->count())->toBe(0);
})->with([
    'no nonce sent' => fn (): array => ['id_token' => FakeOAuthProviders::appleToken('right')],
    'wrong nonce' => fn (): array => ['id_token' => FakeOAuthProviders::appleToken('right'), 'nonce' => 'wrong'],
    // Apple's claim is the SHA-256; a token whose claim is the raw value was not produced by
    // the flow the client runs, so it is refused even though the strings match.
    'raw value in the claim' => fn (): array => ['id_token' => FakeOAuthProviders::appleToken('right', ['nonce' => 'right']), 'nonce' => 'right'],
    'token without a nonce claim' => fn (): array => ['id_token' => FakeOAuthProviders::appleToken('right', ['nonce' => FakeOAuthProviders::ABSENT]), 'nonce' => 'right'],
]);

it('refuses a first Apple sign-in whose token has no email', function (): void {
    postJson('/api/v1/auth/oauth/apple', [
        'id_token' => FakeOAuthProviders::appleToken('n', ['email' => FakeOAuthProviders::ABSENT]),
        'nonce' => 'n',
    ])->assertUnprocessable()->assertExactJson([
        'message' => 'The provider did not share an email address, so no account could be found or created.',
        'code' => 'oauth_email_missing',
    ]);
});

// ---------------------------------------------------------------------------------------------
// Token verification: every check refuses on its own
// ---------------------------------------------------------------------------------------------

it('refuses a token that fails any single verification check', function (string $token): void {
    postJson('/api/v1/auth/oauth/google', ['id_token' => $token])
        ->assertUnauthorized()
        ->assertExactJson(OAUTH_REFUSED);

    expect(User::query()->count())->toBe(0);
    expect(OAuthIdentity::query()->count())->toBe(0);
})->with([
    'another app\'s audience' => fn (): string => FakeOAuthProviders::googleToken(['aud' => 'someone-else.apps.googleusercontent.com']),
    'an audience list without ours' => fn (): string => FakeOAuthProviders::googleToken(['aud' => ['a', 'b']]),
    'the wrong issuer' => fn (): string => FakeOAuthProviders::googleToken(['iss' => 'https://appleid.apple.com']),
    'expired beyond the skew' => fn (): string => FakeOAuthProviders::googleToken(['iat' => time() - 7200, 'exp' => time() - 61]),
    'issued in the future beyond the skew' => fn (): string => FakeOAuthProviders::googleToken(['iat' => time() + 120]),
    'no exp' => fn (): string => FakeOAuthProviders::googleToken(['exp' => FakeOAuthProviders::ABSENT]),
    'a string exp' => fn (): string => FakeOAuthProviders::googleToken(['exp' => (string) (time() + 3600)]),
    'no sub' => fn (): string => FakeOAuthProviders::googleToken(['sub' => '']),
    'signed by a key the provider never published' => fn (): string => FakeOAuthProviders::googleToken(key: FakeOAuthProviders::otherKey()),
    'an unknown kid' => fn (): string => FakeOAuthProviders::googleToken(kid: 'not-a-published-kid'),
    'no kid' => fn (): string => FakeOAuthProviders::googleToken(kid: null),
    'alg none' => fn (): string => (function (): string {
        [$header, $payload] = explode('.', FakeOAuthProviders::sign(['sub' => 'x'], header: ['alg' => 'none']));

        return $header.'.'.$payload.'.';
    })(),
    'HS256 with the public key as the secret' => fn (): string => FakeOAuthProviders::sign(
        ['iss' => 'https://accounts.google.com', 'aud' => FakeOAuthProviders::GOOGLE_IOS_CLIENT_ID, 'sub' => 'x', 'iat' => time(), 'exp' => time() + 60],
        header: ['alg' => 'HS256'],
    ),
    'a tampered payload' => fn (): string => (function (): string {
        [$header, , $signature] = explode('.', FakeOAuthProviders::googleToken());
        $forged = FakeOAuthProviders::googleToken(['sub' => 'someone-else']);

        return $header.'.'.explode('.', $forged)[1].'.'.$signature;
    })(),
    'two segments' => fn (): string => 'abc.def',
    'garbage segments' => fn (): string => '!!!.???.***',
]);

it('accepts a token inside the clock-skew allowance', function (): void {
    postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(['iat' => time() + 30, 'exp' => time() - 30]),
    ])->assertOk();
});

it('never puts the token in a log line', function (): void {
    $logs = captureLogs();
    $token = FakeOAuthProviders::googleToken(['aud' => 'someone-else']);

    postJson('/api/v1/auth/oauth/google', ['id_token' => $token])->assertUnauthorized();

    $records = capturedLogRecords($logs);
    expect($records)->toHaveCount(1);
    expect($records[0]['message'])->toBe('oauth.token_rejected');
    expect($records[0]['context'])->toBe(['event' => 'oauth.token_rejected', 'provider' => 'google', 'reason' => 'Wrong aud.']);
    expect(json_encode($records))->not->toContain(explode('.', $token)[1]);
});

// ---------------------------------------------------------------------------------------------
// Accounts that cannot be signed in to
// ---------------------------------------------------------------------------------------------

it('refuses an address owned by an account deleted inside its grace window', function (): void {
    $user = userWithPassword(attributes: ['email' => 'ada@gmail.test', 'email_verified_at' => now()]);
    $user->delete();

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertConflict()
        ->assertExactJson([
            'message' => 'This email address belongs to an account that cannot be signed in to right now.',
            'code' => 'oauth_account_unavailable',
        ]);
});

it('refuses a linked identity whose account is suspended, with login\'s own refusal', function (): void {
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])->assertOk();
    User::query()->sole()->forceFill(['suspended_at' => now()])->save();

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'These credentials do not match our records.']);
});

it('leaves an OAuth-only account with no password that signs in, until a reset sets one', function (): void {
    Mail::fake();

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])->assertOk();
    $user = User::query()->sole();

    // Not even the digest's own text verifies against it.
    postJson('/api/v1/auth/login', ['email' => 'ada@gmail.test', 'password' => 'TandemOAuthOnlyAccountNoPasswordWasEverSetForThisUser'])->assertUnauthorized();
    postJson('/api/v1/auth/login', ['email' => 'ada@gmail.test', 'password' => ''])->assertUnprocessable();

    $token = requestReset($user);
    postJson('/api/v1/auth/reset-password', [
        'email' => 'ada@gmail.test',
        'token' => $token,
        'password' => 'a brand new password',
    ])->assertSuccessful();

    expect(UnusablePasswordHash::isUnusable($user->refresh()->password_hash))->toBeFalse();
    postJson('/api/v1/auth/login', ['email' => 'ada@gmail.test', 'password' => 'a brand new password'])->assertOk();
});

// ---------------------------------------------------------------------------------------------
// Routing, configuration, validation, rate limiting, key caching
// ---------------------------------------------------------------------------------------------

it('answers 404 for a provider that is not apple or google', function (): void {
    postJson('/api/v1/auth/oauth/facebook', ['id_token' => 'x'])
        ->assertNotFound()
        ->assertExactJson(['message' => 'This sign-in provider is not supported.']);
});

it('answers 503 for a provider with no client IDs configured', function (): void {
    config(['services.oauth.google.client_ids' => []]);

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertStatus(503)
        ->assertExactJson(['message' => 'This sign-in option is not available right now.', 'code' => 'oauth_provider_unavailable']);
});

it('answers 503 when the provider\'s keys cannot be fetched', function (): void {
    // A URI install() never faked: Http::fake() stubs match in registration order, so a second
    // stub for install()'s own URI would never be reached.
    config(['services.oauth.google.jwks_uri' => 'https://google-down.test/certs']);
    Http::fake(['https://google-down.test/certs' => Http::response('down', 500)]);

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertStatus(503)
        ->assertJsonPath('code', 'oauth_provider_unavailable');
});

it('validates the request body', function (array $payload, string $field): void {
    postJson('/api/v1/auth/oauth/google', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'no id_token' => [[], 'id_token'],
    'an oversized id_token' => [['id_token' => str_repeat('a', 8193)], 'id_token'],
    'an empty nonce' => [['id_token' => 'x', 'nonce' => ''], 'nonce'],
    'a bad time zone' => [['id_token' => 'x', 'timezone' => 'Mars/Olympus'], 'timezone'],
    'a bad platform' => [['id_token' => 'x', 'platform' => 'symbian'], 'platform'],
    'an overlong given_name' => [['id_token' => 'x', 'given_name' => str_repeat('a', 81)], 'given_name'],
]);

it('throttles refused sign-ins per IP: ten per fifteen minutes, counting only refusals', function (): void {
    // A success first, to show successes are free.
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])->assertOk();

    for ($i = 0; $i < 10; $i++) {
        postJson('/api/v1/auth/oauth/google', ['id_token' => 'not.a.token'])->assertUnauthorized();
    }

    $response = postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertTooManyRequests();

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(900);
});

it('caches the key set, and refetches it at most once for an unknown kid', function (): void {
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])->assertOk();
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])->assertOk();

    Http::assertSentCount(1);

    // A rotated-in key the cache has not seen: one refetch, then the cooldown holds.
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken(kid: 'rotated')])->assertUnauthorized();
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken(kid: 'rotated-again')])->assertUnauthorized();

    Http::assertSentCount(2);
});

it('verifies with a key that appears in the provider\'s set after a rotation', function (): void {
    config(['services.oauth.google.jwks_uri' => 'https://google-rotating.test/certs']);

    Http::fake([
        'https://google-rotating.test/certs' => Http::sequence()
            ->push(['keys' => [FakeOAuthProviders::jwk(FakeOAuthProviders::key(), 'old')]])
            ->push(['keys' => [
                FakeOAuthProviders::jwk(FakeOAuthProviders::key(), 'old'),
                FakeOAuthProviders::jwk(FakeOAuthProviders::otherKey(), 'new'),
            ]]),
    ]);

    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken(kid: 'old')])->assertOk();
    postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken(kid: 'new', key: FakeOAuthProviders::otherKey())])->assertOk();
});

it('is unauthenticated: a bearer token is neither needed nor consulted', function (): void {
    [, , $access] = signIn();

    withToken($access)->postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertOk()
        ->assertJsonPath('data.user.email', 'ada@gmail.test');

    expect(PersonalAccessToken::count())->toBe(2);
});
