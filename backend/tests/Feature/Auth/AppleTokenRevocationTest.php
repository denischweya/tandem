<?php

declare(strict_types=1);

use App\Infrastructure\Auth\OAuth\AppleCredentials;
use App\Infrastructure\Auth\OAuth\AppleTokenClient;
use App\Infrastructure\Auth\OAuth\Base64Url;
use App\Infrastructure\Auth\OAuth\RevokeAppleRefreshToken;
use App\Models\OAuthIdentity;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Monolog\Handler\TestHandler;
use Tests\Support\FakeOAuthProviders;

use function Pest\Laravel\postJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

// App Store Review Guideline 5.1.1(v): an app offering Sign in with Apple revokes the user's
// Apple tokens when they delete their account. The authorization code is exchanged at sign-in
// (only when Apple server credentials are configured), the refresh token is kept encrypted,
// and deletion or unlinking queues its revocation. No request here reaches Apple: the JWKS
// and both token endpoints are faked and stray requests fail the test.

const APPLE_TOKEN_URI = 'https://apple.test/auth/token';
const APPLE_REVOKE_URI = 'https://apple.test/auth/revoke';
const APPLE_SUBJECT = '001234.abcdef0123456789abcdef0123456789.0123';

function appleSigningKey(): OpenSSLAsymmetricKey
{
    static $key = null;

    if ($key === null) {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if ($key === false) {
            throw new RuntimeException('Could not generate an EC test key.');
        }
    }

    return $key;
}

function configureAppleCredentials(): void
{
    $pem = '';
    openssl_pkey_export(appleSigningKey(), $pem);

    config([
        'services.oauth.apple.team_id' => 'TEAM123456',
        'services.oauth.apple.key_id' => 'KEY1234567',
        // Escaped newlines, the way a one-line env value carries the .p8.
        'services.oauth.apple.private_key' => str_replace("\n", '\n', $pem),
        'services.oauth.apple.bundle_id' => FakeOAuthProviders::APPLE_BUNDLE_ID,
        'services.oauth.apple.token_uri' => APPLE_TOKEN_URI,
        'services.oauth.apple.revoke_uri' => APPLE_REVOKE_URI,
    ]);
}

/** @param array<string, mixed> $body */
function fakeAppleTokenEndpoint(array $body = [], int $status = 200): void
{
    Http::fake([
        APPLE_TOKEN_URI => Http::response($status === 200 ? array_merge([
            'access_token' => 'apple-access',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'apple-refresh-1',
            'id_token' => unsignedJwt(['sub' => APPLE_SUBJECT]),
        ], $body) : $body, $status),
    ]);
}

/** @param array<string, mixed> $claims */
function unsignedJwt(array $claims): string
{
    return Base64Url::encode('{"alg":"RS256"}').'.'.Base64Url::encode((string) json_encode($claims)).'.sig';
}

function signInWithApple(?string $code = 'one-time-code'): void
{
    postJson('/api/v1/auth/oauth/apple', array_filter([
        'id_token' => FakeOAuthProviders::appleToken('raw-nonce'),
        'nonce' => 'raw-nonce',
        'authorization_code' => $code,
    ]))->assertOk();

    forgetAuthenticatedUser();
}

function tokenRequests(): int
{
    return Http::recorded(fn (Request $request): bool => $request->url() === APPLE_TOKEN_URI)->count();
}

/**
 * @return list<array{level: string, message: string, context: array<mixed>}>
 */
function logged(TestHandler $logs, string $message): array
{
    return array_values(array_filter(
        capturedLogRecords($logs),
        fn (array $record): bool => $record['message'] === $message,
    ));
}

beforeEach(function (): void {
    FakeOAuthProviders::install();
});

// ---------------------------------------------------------------------------------------------
// Sign-in: exchanging the authorization code
// ---------------------------------------------------------------------------------------------

it('exchanges the authorization code and keeps the refresh token encrypted', function (): void {
    configureAppleCredentials();
    fakeAppleTokenEndpoint();

    signInWithApple();

    Http::assertSent(function (Request $request): bool {
        if ($request->url() !== APPLE_TOKEN_URI) {
            return false;
        }

        expect($request['client_id'])->toBe(FakeOAuthProviders::APPLE_BUNDLE_ID)
            ->and($request['code'])->toBe('one-time-code')
            ->and($request['grant_type'])->toBe('authorization_code');

        [$header, $claims] = array_map(
            fn (string $part): mixed => json_decode(Base64Url::decode($part), true),
            array_slice(explode('.', (string) $request['client_secret']), 0, 2),
        );

        expect($header)->toBe(['alg' => 'ES256', 'kid' => 'KEY1234567'])
            ->and($claims)->toMatchArray([
                'iss' => 'TEAM123456',
                'aud' => 'https://appleid.apple.com',
                'sub' => FakeOAuthProviders::APPLE_BUNDLE_ID,
            ]);

        return true;
    });

    $identity = OAuthIdentity::query()->sole();
    expect($identity->provider_refresh_token)->toBe('apple-refresh-1');

    $stored = DB::table('oauth_identities')->value('provider_refresh_token');
    expect(is_string($stored) && ! str_contains($stored, 'apple-refresh-1'))->toBeTrue();
    expect($identity->toArray())->not->toHaveKey('provider_refresh_token');
});

it('signs in without any request to Apple when the server credentials are not configured', function (): void {
    signInWithApple();

    expect(tokenRequests())->toBe(0)
        ->and(OAuthIdentity::query()->sole()->provider_refresh_token)->toBeNull();
});

it('still signs in when the exchange fails, and logs the reason without the code', function (): void {
    configureAppleCredentials();
    fakeAppleTokenEndpoint(['error' => 'invalid_grant'], 400);
    $logs = captureLogs();

    signInWithApple();

    expect(OAuthIdentity::query()->sole()->provider_refresh_token)->toBeNull();
    $records = logged($logs, 'oauth.apple_code_exchange_failed');
    expect($records)->toHaveCount(1)
        ->and($records[0]['level'])->toBe('WARNING')
        ->and($records[0]['context'])->toMatchArray(['reason' => 'invalid_grant', 'status' => 400])
        ->and(str_contains((string) json_encode(capturedLogRecords($logs)), 'one-time-code'))->toBeFalse();
});

it('keeps no token when Apple answers for a different Apple ID', function (): void {
    configureAppleCredentials();
    fakeAppleTokenEndpoint(['id_token' => unsignedJwt(['sub' => 'someone-else'])]);

    signInWithApple();

    expect(OAuthIdentity::query()->sole()->provider_refresh_token)->toBeNull();
});

it('does not exchange again once the identity holds a token', function (): void {
    configureAppleCredentials();
    fakeAppleTokenEndpoint();

    signInWithApple();
    signInWithApple('second-code');

    expect(tokenRequests())->toBe(1);
});

it('does nothing without a code, and ignores a code sent with Google', function (): void {
    configureAppleCredentials();
    fakeAppleTokenEndpoint();

    signInWithApple(null);
    postJson('/api/v1/auth/oauth/google', [
        'id_token' => FakeOAuthProviders::googleToken(),
        'authorization_code' => 'ignored',
    ])->assertOk();

    expect(tokenRequests())->toBe(0);
});

it('refuses an oversized authorization code', function (): void {
    postJson('/api/v1/auth/oauth/apple', [
        'id_token' => FakeOAuthProviders::appleToken('raw-nonce'),
        'nonce' => 'raw-nonce',
        'authorization_code' => str_repeat('a', 2049),
    ])->assertUnprocessable()->assertJsonValidationErrors('authorization_code');
});

// ---------------------------------------------------------------------------------------------
// Deletion and unlinking queue the revocation
// ---------------------------------------------------------------------------------------------

/** @return array{User, string} */
function appleUserWithToken(): array
{
    configureAppleCredentials();
    fakeAppleTokenEndpoint();

    $access = postJson('/api/v1/auth/oauth/apple', [
        'id_token' => FakeOAuthProviders::appleToken('raw-nonce'),
        'nonce' => 'raw-nonce',
        'authorization_code' => 'one-time-code',
    ])->assertOk()->json('data.access_token');

    forgetAuthenticatedUser();

    return [User::query()->sole(), is_string($access) ? $access : ''];
}

it('queues revocation of the Apple token when the account is deleted', function (): void {
    [$user, $access] = appleUserWithToken();
    Queue::fake();

    withToken($access)->deleteJson('/api/v1/me')->assertNoContent();

    Queue::assertPushed(RevokeAppleRefreshToken::class, fn (RevokeAppleRefreshToken $job): bool => $job->refreshToken === 'apple-refresh-1'
        && $job->userId === $user->id
        && $job->reason === 'account_deleted'
        && $job->queue === 'low');
    expect(OAuthIdentity::query()->count())->toBe(0);
});

it('revokes at Apple end to end when the account is deleted', function (): void {
    [, $access] = appleUserWithToken();
    Http::fake([APPLE_REVOKE_URI => Http::response('', 200)]);

    withToken($access)->deleteJson('/api/v1/me')->assertNoContent();

    Http::assertSent(fn (Request $request): bool => $request->url() === APPLE_REVOKE_URI
        && $request['token'] === 'apple-refresh-1'
        && $request['token_type_hint'] === 'refresh_token'
        && $request['client_id'] === FakeOAuthProviders::APPLE_BUNDLE_ID);
});

it('queues the revocation after commit, so Apple can neither delay nor undo a deletion', function (): void {
    [$user, $access] = appleUserWithToken();
    Queue::fake();

    withToken($access)->deleteJson('/api/v1/me')->assertNoContent();

    // In production the queue is asynchronous; afterCommit additionally means a revocation is
    // never sent for a deletion that rolled back. A failing revocation is the job's problem
    // (retries, then `oauth.apple_revocation_failed`), covered below.
    Queue::assertPushed(RevokeAppleRefreshToken::class, fn (RevokeAppleRefreshToken $job): bool => $job->afterCommit === true);
    expect(User::withTrashed()->find($user->id)?->trashed())->toBeTrue();
});

it('deletes the account and logs when the stored token no longer decrypts', function (): void {
    [$user, $access] = appleUserWithToken();
    DB::table('oauth_identities')->update(['provider_refresh_token' => 'not-ciphertext']);
    Queue::fake();
    $logs = captureLogs();

    withToken($access)->deleteJson('/api/v1/me')->assertNoContent();

    Queue::assertNothingPushed();
    expect(User::withTrashed()->find($user->id)?->trashed())->toBeTrue();
    $records = logged($logs, 'oauth.apple_revocation_failed');
    expect($records)->toHaveCount(1)
        ->and($records[0]['level'])->toBe('ERROR')
        ->and($records[0]['context']['error'] ?? null)->toBe('stored_token_undecryptable');
});

it('queues revocation when Apple is unlinked', function (): void {
    [$user, $access] = appleUserWithToken();
    // A password, so Apple is not the only way in and may be unlinked.
    $user->forceFill(['password_hash' => bcrypt('a-real-password')])->save();
    Queue::fake();

    withToken($access)->deleteJson('/api/v1/me/identities/apple')->assertNoContent();

    Queue::assertPushed(RevokeAppleRefreshToken::class, fn (RevokeAppleRefreshToken $job): bool => $job->reason === 'unlink');
});

it('queues nothing for an identity without a token', function (): void {
    $access = postJson('/api/v1/auth/oauth/google', ['id_token' => FakeOAuthProviders::googleToken()])
        ->assertOk()->json('data.access_token');
    forgetAuthenticatedUser();
    Queue::fake();

    withToken(is_string($access) ? $access : '')->deleteJson('/api/v1/me')->assertNoContent();

    Queue::assertNothingPushed();
});

// ---------------------------------------------------------------------------------------------
// The job
// ---------------------------------------------------------------------------------------------

it('encrypts its payload and retries with backoff', function (): void {
    $job = new RevokeAppleRefreshToken('t', 'u', 'account_deleted');

    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->tries)->toBe(5)
        ->and($job->backoff())->toBe([60, 300, 900, 3600]);
});

it('treats an already-dead token as revoked', function (): void {
    configureAppleCredentials();
    Http::fake([APPLE_REVOKE_URI => Http::response(['error' => 'invalid_grant'], 400)]);

    (new RevokeAppleRefreshToken('t', 'u', 'account_deleted'))->handle(app(AppleTokenClient::class));

    Http::assertSentCount(1);
});

it('throws on a transient failure so the queue retries', function (): void {
    configureAppleCredentials();
    Http::fake([APPLE_REVOKE_URI => Http::response(['error' => 'server_error'], 503)]);

    (new RevokeAppleRefreshToken('t', 'u', 'account_deleted'))->handle(app(AppleTokenClient::class));
})->throws(RuntimeException::class, 'HTTP 503');

it('skips and logs, without a request, when credentials were removed', function (): void {
    $logs = captureLogs();

    (new RevokeAppleRefreshToken('t', 'u', 'account_deleted'))->handle(app(AppleTokenClient::class));

    Http::assertNotSent(fn (Request $request): bool => $request->url() === APPLE_REVOKE_URI);
    expect(logged($logs, 'oauth.apple_revocation_skipped'))->toHaveCount(1);
});

it('reads no credentials until all four are configured', function (): void {
    config([
        'services.oauth.apple.team_id' => 'TEAM',
        'services.oauth.apple.key_id' => 'KID',
        'services.oauth.apple.private_key' => null,
        'services.oauth.apple.bundle_id' => 'app.tandem.mobile',
    ]);

    expect(AppleCredentials::fromConfig())->toBeNull();

    config(['services.oauth.apple.private_key' => '-----BEGIN PRIVATE KEY-----\\nabc\\n-----END PRIVATE KEY-----']);

    expect(AppleCredentials::fromConfig()?->privateKey)
        ->toBe("-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----");
});

it('logs a final failure for an operator', function (): void {
    $logs = captureLogs();

    (new RevokeAppleRefreshToken('t', 'u-1', 'unlink'))->failed(new RuntimeException('HTTP 503'));

    $records = logged($logs, 'oauth.apple_revocation_failed');
    expect($records)->toHaveCount(1)
        ->and($records[0]['context']['user_id'] ?? null)->toBe('u-1')
        ->and(in_array('t', $records[0]['context'], true))->toBeFalse();
});
