<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Domain\Shared\PhoneNumber;

/**
 * The one way the application sends a text message. Which gateway carries it is configuration
 * (config/services.php `sms.driver`): Twilio when its credentials are set, otherwise a driver
 * that only writes to the log, so local development and the test suite never need an account.
 */
interface SmsSender
{
    /**
     * Whether the gateway accepted the message for delivery. Acceptance is not delivery - a
     * handset that is switched off still receives nothing - but it is the last thing a request
     * can know. False when the gateway refuses the message or cannot be reached; why is for
     * the log, never for the caller, because it can name a gateway error code or an account
     * problem. A boolean rather than an exception, so a refusal cannot escape as a 500.
     */
    public function send(PhoneNumber $to, string $body): bool;
}
