<?php

declare(strict_types=1);

use App\Domain\Shared\Clock;
use App\Domain\Shared\FrozenClock;
use App\Infrastructure\Auth\EmailVerificationLink;
use App\Infrastructure\Notifications\Mail\VerifyEmailMail;
use App\Infrastructure\Outbox\OutboxDispatcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

it('verifies a user presenting a valid signed payload', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();

    postJson('/api/v1/auth/verify-email?'.signedVerificationQuery($user))
        ->assertOk()
        ->assertJsonPath('data.email_verified', true);

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

it('is idempotent, and does not re-stamp an already verified address', function (): void {
    // Two things this test could not see before. Its user came from the plain factory, which
    // is already verified, so the FIRST call never exercised the unverified -> verified
    // transition; and ->not->toBeNull() cannot tell a preserved timestamp from a fresh one, so
    // deleting VerifyEmail::execute()'s early return changed nothing observable.
    //
    // A frozen clock, moved between the two calls, is what makes the re-stamp visible: the
    // second call runs a day later, and email_verified_at must still read the first instant.
    //
    // Frozen at the real instant rather than a fixed date, because EmailVerificationLink also
    // reads this Clock for the link's 24-hour expiry, while signatureHasNotExpired() compares
    // against Carbon's real now(). A clock set to a fixed past date therefore mints a link
    // that is already expired and the first request 403s - measured, which is why this is a
    // relative freeze.
    $first = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    app()->instance(Clock::class, new FrozenClock($first));

    $user = User::factory()->unverified()->hasProfile()->create();
    $query = signedVerificationQuery($user);

    postJson('/api/v1/auth/verify-email?'.$query)->assertOk()->assertJsonPath('data.email_verified', true);

    expect($user->refresh()->email_verified_at?->toDateTimeImmutable()->format('Y-m-d H:i:s'))
        ->toBe($first->format('Y-m-d H:i:s'));

    app()->instance(Clock::class, new FrozenClock($first->modify('+1 day')));

    postJson('/api/v1/auth/verify-email?'.$query)->assertOk()->assertJsonPath('data.email_verified', true);

    expect($user->refresh()->email_verified_at?->toDateTimeImmutable()->format('Y-m-d H:i:s'))
        ->toBe($first->format('Y-m-d H:i:s'));
});

it('rejects a tampered signature', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();
    $query = signedVerificationQuery($user);

    postJson('/api/v1/auth/verify-email?'.$query.'x')->assertForbidden();

    expect($user->refresh()->email_verified_at)->toBeNull();
});

it('rejects a link whose hash does not match the current email', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();
    $query = signedVerificationQuery($user);

    // The email changed after the link was sent. The signature is still valid - it is the
    // sha1(email) hash inside it that must stop this, which is the whole reason the hash is
    // in the payload rather than just the id.
    $user->forceFill(['email' => 'moved@example.test'])->save();

    postJson('/api/v1/auth/verify-email?'.$query)->assertForbidden();

    expect($user->refresh()->email_verified_at)->toBeNull();
});

it('rejects an expired link', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();

    $expired = URL::temporarySignedRoute(
        'auth.verify-email',
        now()->subMinute(),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    postJson('/api/v1/auth/verify-email?'.parse_url($expired, PHP_URL_QUERY))
        ->assertForbidden();
});

it('returns 403 and not 404 for an unknown user id, leaking nothing about which ids exist', function (): void {
    $unknown = (string) Str::uuid7();

    $signed = URL::temporarySignedRoute(
        'auth.verify-email',
        now()->addHour(),
        ['id' => $unknown, 'hash' => sha1('whoever@example.test')],
    );

    // A signed link for a nonexistent user is indistinguishable from one whose hash does not
    // match: both are "this link is not valid". Returning 404 here would make the endpoint an
    // account-existence oracle for anyone able to mint a link for an id of their choosing -
    // which means anyone holding the APP_KEY, and NOT, as this comment used to say, anyone
    // holding any valid link: the signature covers the id, so substituting another id
    // invalidates it. See VerifyEmail::forSignedPayload() for the measurement.
    postJson('/api/v1/auth/verify-email?'.parse_url($signed, PHP_URL_QUERY))
        ->assertForbidden();
});

// THE LINK ITSELF. Everything above mints a query and posts it straight back to the same test
// application, on the same root it was minted under - which is the one arrangement production
// never has. These are the regression tests for "the email does not have a valid link".

it('builds a well-formed link to the web app carrying exactly the four signed parameters', function (): void {
    // A trailing slash on purpose, so rtrim() is exercised.
    config(['app.web_url' => 'https://app.example.test/']);

    $user = User::factory()->unverified()->hasProfile()->create();

    $link = app(EmailVerificationLink::class)->for($user);

    expect(filter_var($link, FILTER_VALIDATE_URL))->toBe($link);

    $parts = parse_url($link);
    expect($parts['scheme'] ?? null)->toBe('https');
    expect($parts['host'] ?? null)->toBe('app.example.test');
    expect($parts['path'] ?? null)->toBe('/verify-email');
    expect($parts)->not->toHaveKey('port');
    expect($parts)->not->toHaveKey('fragment');

    parse_str((string) ($parts['query'] ?? ''), $query);
    expect(array_keys($query))->toEqualCanonicalizing(['id', 'hash', 'expires', 'signature']);
    expect($query['id'])->toBe($user->id);
    expect($query['hash'])->toBe(sha1($user->email));
    expect($query['expires'])->toMatch('/^\d+$/');
    expect((int) $query['expires'])->toBeGreaterThan(time() + 23 * 3600);
    expect($query['signature'])->toMatch('/^[0-9a-f]{64}$/');
});

it('falls back to APP_URL for the link origin when APP_WEB_URL is not set', function (): void {
    // config/app.php is re-evaluated against the environment this test controls, because the
    // fallback lives in that file and not in anything config() can be told afterwards.
    $read = function (array $env): mixed {
        $saved = [];
        foreach (['APP_WEB_URL', 'APP_URL'] as $name) {
            $saved[$name] = $_ENV[$name] ?? null;
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
        foreach ($env as $name => $value) {
            $_ENV[$name] = $value;
        }

        try {
            return (require base_path('config/app.php'))['web_url'];
        } finally {
            foreach ($saved as $name => $value) {
                unset($_ENV[$name]);
                if ($value !== null) {
                    $_ENV[$name] = $value;
                }
            }
        }
    };

    expect($read(['APP_URL' => 'https://tandem.example.test']))->toBe('https://tandem.example.test');
    expect($read(['APP_URL' => 'https://tandem.example.test', 'APP_WEB_URL' => '']))->toBe('https://tandem.example.test');
    expect($read(['APP_URL' => 'https://api.example.test', 'APP_WEB_URL' => 'https://app.example.test']))->toBe('https://app.example.test');
    expect($read([]))->toBe('http://localhost:3000');
});

it('round-trips the link from the mailed message through verification', function (): void {
    Mail::fake();
    config(['app.web_url' => 'https://app.example.test']);

    postJson('/api/v1/auth/register', validRegistration())->assertCreated();
    app(OutboxDispatcher::class)->dispatchPending();

    $mailed = null;
    Mail::assertSent(VerifyEmailMail::class, function (VerifyEmailMail $mail) use (&$mailed): bool {
        $mailed = $mail;

        return true;
    });
    assert($mailed instanceof VerifyEmailMail);

    // What the recipient's mail client actually gets: the href in the rendered HTML, entity
    // decoded exactly as a browser decodes an attribute value.
    preg_match('/<a href="([^"]+)"/', $mailed->render(), $matches);
    $href = html_entity_decode($matches[1] ?? '', ENT_QUOTES | ENT_HTML5);

    expect($href)->toBe($mailed->verificationUrl);
    expect($href)->toStartWith('https://app.example.test/verify-email?');

    $user = User::query()->where('email', 'ada@example.test')->sole();
    expect($user->email_verified_at)->toBeNull();

    postJson('/api/v1/auth/verify-email?'.parse_url($href, PHP_URL_QUERY))
        ->assertOk()
        ->assertJsonPath('data.email_verified', true);

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

it('verifies whatever scheme and host the relaying request arrives on', function (string $root): void {
    // THE ROOT CAUSE. The link is minted on the CLI by the outbox dispatcher, under APP_URL.
    // It is relayed by the web app's server on a private address (production's
    // API_BASE_URL is http://127.0.0.1:<port>/api/v1) and by the phone through a
    // TLS-terminating proxy. An absolute signature covers the scheme and host, so none of
    // those requests could ever reproduce it: every emailed link answered 403.
    URL::forceRootUrl('https://tandem.example.test');
    URL::forceScheme('https');
    $user = User::factory()->unverified()->hasProfile()->create();
    $query = signedVerificationQuery($user);
    URL::forceRootUrl(null);
    URL::forceScheme(null);

    postJson($root.'/api/v1/auth/verify-email?'.$query)
        ->assertOk()
        ->assertJsonPath('data.email_verified', true);
})->with([
    'the web app server, on loopback' => 'http://127.0.0.1:8090',
    'plain http behind a TLS-terminating proxy' => 'http://tandem.example.test',
    'the public origin' => 'https://tandem.example.test',
]);

it('still refuses a relayed link whose path or parameters were altered', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();
    $other = User::factory()->unverified()->hasProfile()->create();
    $query = signedVerificationQuery($user);

    postJson('http://127.0.0.1:8090/api/v1/auth/verify-email?'.str_replace($user->id, $other->id, $query))
        ->assertForbidden();
    postJson('http://127.0.0.1:8090/api/v1/auth/verify-email?'.preg_replace('/expires=\d+/', 'expires=9999999999', $query))
        ->assertForbidden();

    expect($user->refresh()->email_verified_at)->toBeNull();
    expect($other->refresh()->email_verified_at)->toBeNull();
});

it('still honours a link mailed before signatures became relative', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();

    $absolute = URL::temporarySignedRoute(
        'auth.verify-email',
        now()->addHour(),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    postJson('/api/v1/auth/verify-email?'.parse_url($absolute, PHP_URL_QUERY))
        ->assertOk()
        ->assertJsonPath('data.email_verified', true);
});
