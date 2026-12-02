<?php

declare(strict_types=1);

namespace App\Application\Plans;

/**
 * The outcome of POST /plans/{plan}/invites/sms: one row per distinct number requested, in
 * request order. Every number is one the caller supplied, so echoing it tells them nothing.
 */
final readonly class SmsInviteResults
{
    /** @param  list<SmsInviteResult>  $results */
    public function __construct(public array $results) {}
}
