<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

/**
 * Where a busy block came from (blueprint §153's `source`). Only Device has a writer today: the
 * mobile app uploads busy intervals read from the phone's own calendars, which already include
 * iCloud, Google and Outlook accounts synced to the device. Manual is reserved for blocks a user
 * types in by hand; provider sources (google, microsoft) arrive with server-side calendar sync.
 */
enum BusySource: string
{
    case Device = 'device';
    case Manual = 'manual';
}
