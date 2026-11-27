<?php

declare(strict_types=1);

use App\Application\Auth\ResendEmailVerification;
use App\Infrastructure\Notifications\Mail\VerifyEmailMail;
use App\Infrastructure\Outbox\OutboxDispatcher;
use App\Models\OutboxEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

// No RateLimiter::clear(): CACHE_STORE is 'array' under phpunit.xml and the application is
// rebuilt per test, so limiter state never crosses a test boundary - see PasswordResetTest.
beforeEach(function (): void {
    Mail::fake();
});

const RESEND_URI = '/api/v1/auth/email/verification-notification';

it('queues a verification email for an unverified user and answers 202', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();

    withToken(bearerFor($user))->postJson(RESEND_URI)->assertStatus(202)->assertNoContent(202);

    $event = OutboxEvent::sole();
    expect($event->event_type)->toBe(ResendEmailVerification::EVENT_TYPE);
    expect($event->aggregate_id)->toBe($user->id);
    expect($event->payload)->toBe(['user_id' => $user->id]);

    // Through the outbox, after the response - never inline in the request.
    Mail::assertNothingSent();

    expect(app(OutboxDispatcher::class)->dispatchPending()->published)->toBe(1);

    Mail::assertSent(VerifyEmailMail::class, fn (VerifyEmailMail $mail) => $mail->hasTo($user->email));
});

it('answers 204 and sends nothing when the address is already verified', function (): void {
    $user = User::factory()->hasProfile()->create();

    withToken(bearerFor($user))->postJson(RESEND_URI)->assertNoContent();

    expect(OutboxEvent::count())->toBe(0);

    app(OutboxDispatcher::class)->dispatchPending();
    Mail::assertNothingSent();
});

it('sends nothing when the address was verified between the request and the dispatch', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();

    withToken(bearerFor($user))->postJson(RESEND_URI)->assertStatus(202);

    $user->forceFill(['email_verified_at' => now()])->save();

    // Published, not retried: there is nothing wrong, only nothing to send.
    expect(app(OutboxDispatcher::class)->dispatchPending()->published)->toBe(1);
    Mail::assertNothingSent();
});

it('requires authentication', function (): void {
    postJson(RESEND_URI)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

    expect(OutboxEvent::count())->toBe(0);
});

it('answers 401 as JSON even without an Accept header', function (): void {
    // post(), not postJson(): no Accept header at all, the way curl or an uptime probe sends it.
    post(RESEND_URI)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
});

it('limits resends to one per minute per user, with Retry-After', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();
    $token = bearerFor($user);

    withToken($token)->postJson(RESEND_URI)->assertStatus(202);

    $limited = withToken($token)->postJson(RESEND_URI)->assertTooManyRequests();
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
    expect($limited->json('message'))->toBeString();

    // The refused request queued nothing.
    expect(OutboxEvent::count())->toBe(1);

    travel(61)->seconds();

    withToken($token)->postJson(RESEND_URI)->assertStatus(202);
    expect(OutboxEvent::count())->toBe(2);
});

it('limits resends to six per hour per user', function (): void {
    $user = User::factory()->unverified()->hasProfile()->create();
    $token = bearerFor($user);

    for ($i = 0; $i < 6; $i++) {
        withToken($token)->postJson(RESEND_URI)->assertStatus(202);
        travel(61)->seconds();
    }

    // Past the per-minute window, so only the hourly limit can be refusing this one.
    $limited = withToken($token)->postJson(RESEND_URI)->assertTooManyRequests();
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(60);
    expect(OutboxEvent::count())->toBe(6);
});

it('keys the limit on the user, so another user on the same IP is unaffected', function (): void {
    $first = User::factory()->unverified()->hasProfile()->create();
    $second = User::factory()->unverified()->hasProfile()->create();

    withToken(bearerFor($first))->postJson(RESEND_URI)->assertStatus(202);
    withToken(bearerFor($first))->postJson(RESEND_URI)->assertTooManyRequests();

    withToken(bearerFor($second))->postJson(RESEND_URI)->assertStatus(202);
});

it('leaves an earlier link valid: a resent link does not invalidate the first', function (): void {
    // Verification links are stateless temporary signed URLs (EmailVerificationLink): nothing
    // is stored per link, so issuing a new one cannot revoke an old one. Each stays valid until
    // its own expiry or an email change. This pins that design so a change to it is deliberate.
    $user = User::factory()->unverified()->hasProfile()->create();
    $original = signedVerificationQuery($user);

    withToken(bearerFor($user))->postJson(RESEND_URI)->assertStatus(202);
    app(OutboxDispatcher::class)->dispatchPending();

    $resent = null;
    Mail::assertSent(VerifyEmailMail::class, function (VerifyEmailMail $mail) use (&$resent): bool {
        $resent = $mail->verificationUrl;

        return true;
    });
    expect($resent)->toBeString()->toContain('/verify-email?');

    forgetAuthenticatedUser();

    postJson('/api/v1/auth/verify-email?'.$original)->assertOk()->assertJsonPath('data.email_verified', true);

    // The new link still works too, and is idempotent on the now verified address.
    postJson('/api/v1/auth/verify-email?'.parse_url((string) $resent, PHP_URL_QUERY))
        ->assertOk()
        ->assertJsonPath('data.email_verified', true);
});
