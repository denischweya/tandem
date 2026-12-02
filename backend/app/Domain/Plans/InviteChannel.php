<?php

declare(strict_types=1);

namespace App\Domain\Plans;

/**
 * How an invite link reached the person it was minted for - the `channel` a member.invited
 * activity row carries. `link` is handed to the inviter to share themselves; `email` and `sms`
 * are delivered by the API.
 */
enum InviteChannel: string
{
    case Link = 'link';
    case Email = 'email';
    case Sms = 'sms';
}
