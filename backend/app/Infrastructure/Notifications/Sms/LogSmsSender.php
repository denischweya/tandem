<?php

declare(strict_types=1);

namespace App\Infrastructure\Notifications\Sms;

use App\Application\Notifications\SmsSender;
use App\Domain\Shared\PhoneNumber;
use Illuminate\Support\Facades\Log;

/**
 * The driver used when no gateway is configured: nothing leaves the machine, and the message
 * is written to the log instead - Mailpit's role for email.
 *
 * The body is logged only with $logBody (APP_DEBUG). An invite text carries the invite link,
 * which is a credential, and outside a debugging environment a credential does not belong in
 * a log file; there the line records that a message would have been sent and how long it was.
 */
final readonly class LogSmsSender implements SmsSender
{
    public function __construct(private bool $logBody) {}

    public function send(PhoneNumber $to, string $body): bool
    {
        Log::info('sms.logged_not_sent', [
            'to' => $this->logBody ? $to->toString() : $to->masked(),
            'body' => $this->logBody ? $body : null,
            'length' => mb_strlen($body),
        ]);

        return true;
    }
}
