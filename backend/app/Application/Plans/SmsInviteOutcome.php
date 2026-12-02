<?php

declare(strict_types=1);

namespace App\Application\Plans;

/**
 * What happened to one number in POST /plans/{plan}/invites/sms.
 *
 * `already_invited` is only ever about THIS Plan, which the caller already organises, so it
 * tells them nothing new. Every other reason a text did not go out - the gateway refused it,
 * or that number has had its share of invites from anyone today - is one undifferentiated
 * `failed`, so the response cannot be used to learn who else has been texting a number.
 */
enum SmsInviteOutcome: string
{
    case Sent = 'sent';
    case AlreadyInvited = 'already_invited';
    case Failed = 'failed';
}
