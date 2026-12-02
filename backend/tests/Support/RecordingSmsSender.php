<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Notifications\SmsSender;
use App\Domain\Shared\PhoneNumber;

/**
 * An SmsSender that sends nothing and remembers what it was asked to send. Numbers listed in
 * $refuse fail the way a gateway refusal does.
 */
final class RecordingSmsSender implements SmsSender
{
    /** @var list<array{to: string, body: string}> */
    public array $sent = [];

    /** @param  list<string>  $refuse */
    public function __construct(private array $refuse = []) {}

    public function send(PhoneNumber $to, string $body): bool
    {
        if (in_array($to->toString(), $this->refuse, true)) {
            return false;
        }

        $this->sent[] = ['to' => $to->toString(), 'body' => $body];

        return true;
    }
}
