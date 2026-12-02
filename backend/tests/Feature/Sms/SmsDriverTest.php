<?php

declare(strict_types=1);

use App\Application\Notifications\SmsSender;
use App\Domain\Shared\PhoneNumber;
use App\Infrastructure\Notifications\Sms\LogSmsSender;
use App\Infrastructure\Notifications\Sms\TwilioSmsSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** @param  array<string, string|null>  $overrides */
function configureTwilio(array $overrides = []): void
{
    config(['services.twilio' => array_merge([
        'account_sid' => 'ACtest',
        'auth_token' => 'secret-token',
        'from' => '+15005550006',
        'messaging_service_sid' => null,
    ], $overrides)]);
}

it('uses the log driver when no Twilio credentials are set', function (): void {
    expect(config('services.sms.driver'))->toBeNull();
    expect(app(SmsSender::class))->toBeInstanceOf(LogSmsSender::class);
});

it('uses Twilio once the credentials and a sender are set', function (): void {
    configureTwilio();

    expect(app(SmsSender::class))->toBeInstanceOf(TwilioSmsSender::class);
});

it('stays on the log driver while a Twilio credential is still missing', function (array $missing): void {
    configureTwilio($missing);

    expect(app(SmsSender::class))->toBeInstanceOf(LogSmsSender::class);
})->with([
    'no account sid' => [['account_sid' => null]],
    'no auth token' => [['auth_token' => '']],
    'no sender at all' => [['from' => null, 'messaging_service_sid' => '  ']],
]);

it('lets SMS_DRIVER force the log driver even with Twilio configured', function (): void {
    configureTwilio();
    config(['services.sms.driver' => 'log']);

    expect(app(SmsSender::class))->toBeInstanceOf(LogSmsSender::class);
});

it('fails loudly when SMS_DRIVER forces Twilio without credentials, or names an unknown driver', function (): void {
    config(['services.sms.driver' => 'twilio']);
    expect(fn () => app(SmsSender::class))->toThrow(InvalidArgumentException::class);

    config(['services.sms.driver' => 'carrier-pigeon']);
    expect(fn () => app(SmsSender::class))->toThrow(InvalidArgumentException::class, 'carrier-pigeon');
});

it('posts a form-encoded message to Twilio with basic auth and the From number', function (): void {
    Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123', 'status' => 'queued'], 201)]);
    configureTwilio();

    expect(app(SmsSender::class)->send(PhoneNumber::fromString('+254712345678'), 'Hello from Tandem'))->toBeTrue();

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        return $request->method() === 'POST'
            && $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/ACtest/Messages.json'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('ACtest:secret-token'))
            && $request->isForm()
            && $request->data() === ['To' => '+254712345678', 'Body' => 'Hello from Tandem', 'From' => '+15005550006'];
    });
});

it('prefers the messaging service over a From number', function (): void {
    Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201)]);
    configureTwilio(['messaging_service_sid' => 'MGtest']);

    app(SmsSender::class)->send(PhoneNumber::fromString('+254712345678'), 'Hello');

    Http::assertSent(fn (Request $request): bool => $request->data() === [
        'To' => '+254712345678',
        'Body' => 'Hello',
        'MessagingServiceSid' => 'MGtest',
    ]);
});

it('reports a Twilio refusal as not sent and logs the code, never the number or the body', function (): void {
    Http::fake(['api.twilio.com/*' => Http::response(['code' => 21211, 'message' => 'Invalid To number +254712345678'], 400)]);
    configureTwilio();
    $logs = captureLogs();

    expect(app(SmsSender::class)->send(PhoneNumber::fromString('+254712345678'), 'A secret link'))->toBeFalse();

    $records = capturedLogRecords($logs);

    expect($records)->toHaveCount(1);
    expect($records[0]['message'])->toBe('sms.twilio.refused');
    expect($records[0]['context'])->toBe(['to' => '+254*******78', 'status' => 400, 'code' => 21211]);
    $logged = json_encode($records);

    expect($logged)->not->toContain('712345678');
    expect($logged)->not->toContain('A secret link');
    expect($logged)->not->toContain('secret-token');
});

it('reports an unreachable Twilio as not sent', function (): void {
    Http::fake(fn () => throw new ConnectionException('timed out'));
    configureTwilio();

    expect(app(SmsSender::class)->send(PhoneNumber::fromString('+254712345678'), 'Hello'))->toBeFalse();
});

it('logs the whole message only when debugging, and a masked number otherwise', function (): void {
    $logs = captureLogs();

    (new LogSmsSender(logBody: false))->send(PhoneNumber::fromString('+254712345678'), 'A secret link');
    (new LogSmsSender(logBody: true))->send(PhoneNumber::fromString('+254712345678'), 'A secret link');

    $records = capturedLogRecords($logs);

    expect($records[0]['context'])->toBe(['to' => '+254*******78', 'body' => null, 'length' => 13]);
    expect($records[1]['context'])->toBe(['to' => '+254712345678', 'body' => 'A secret link', 'length' => 13]);
});
