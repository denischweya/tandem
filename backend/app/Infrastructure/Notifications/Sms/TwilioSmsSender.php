<?php

declare(strict_types=1);

namespace App\Infrastructure\Notifications\Sms;

use App\Application\Notifications\SmsSender;
use App\Domain\Shared\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Twilio's Programmable Messaging REST API (POST /2010-04-01/Accounts/{sid}/Messages.json),
 * called through Laravel's HTTP client rather than Twilio's SDK: it is one form-encoded POST
 * with basic auth, and a pinned dependency list is worth more than a wrapper around that.
 *
 * The sender is either a Messaging Service (preferred: Twilio picks the number, and handles
 * opt-outs and sender pools) or a single From number or alphanumeric sender id.
 *
 * Nothing here logs the recipient in full, the body or the credentials - only the HTTP status
 * and Twilio's own numeric error code.
 */
final readonly class TwilioSmsSender implements SmsSender
{
    private const TIMEOUT_SECONDS = 10;

    public function __construct(
        private string $accountSid,
        private string $authToken,
        private ?string $from,
        private ?string $messagingServiceSid,
        private string $baseUrl = 'https://api.twilio.com',
    ) {
        if ($accountSid === '' || $authToken === '') {
            throw new InvalidArgumentException('Twilio needs TWILIO_ACCOUNT_SID and TWILIO_AUTH_TOKEN.');
        }

        if (($from ?? '') === '' && ($messagingServiceSid ?? '') === '') {
            throw new InvalidArgumentException('Twilio needs TWILIO_MESSAGING_SERVICE_SID or TWILIO_FROM.');
        }
    }

    public function send(PhoneNumber $to, string $body): bool
    {
        $sender = ($this->messagingServiceSid ?? '') !== ''
            ? ['MessagingServiceSid' => $this->messagingServiceSid]
            : ['From' => $this->from];

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->withBasicAuth($this->accountSid, $this->authToken)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(
                    rtrim($this->baseUrl, '/').'/2010-04-01/Accounts/'.rawurlencode($this->accountSid).'/Messages.json',
                    ['To' => $to->toString(), 'Body' => $body, ...$sender],
                );
        } catch (ConnectionException) {
            Log::warning('sms.twilio.unreachable', ['to' => $to->masked()]);

            return false;
        }

        if (! $response->successful()) {
            $code = $response->json('code');

            Log::warning('sms.twilio.refused', [
                'to' => $to->masked(),
                'status' => $response->status(),
                'code' => is_int($code) ? $code : null,
            ]);

            return false;
        }

        return true;
    }
}
