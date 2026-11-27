<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

/**
 * One member's standing for one candidate slot. Unknown is deliberately not Free: a member
 * whose calendar was never synced for the slot's time is not evidence of a free person.
 */
enum MemberAvailability: string
{
    case Free = 'free';
    case Maybe = 'maybe';
    case Busy = 'busy';
    case Unknown = 'unknown';
}
