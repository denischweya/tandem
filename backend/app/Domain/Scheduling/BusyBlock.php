<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Blueprint §153's BusyBlock: an interval during which one member is unavailable, with no
 * title, location or attendee - the engine never sees what the member is doing, only that
 * they are doing something. Half-open, [start, end): a block ending at 18:00 does not collide
 * with a slot starting at 18:00.
 *
 * tentative = a soft constraint (a "maybe" on the device calendar): its owner counts as Maybe
 * for an overlapping slot rather than Busy.
 */
final readonly class BusyBlock
{
    public int $start;

    public int $end;

    public function __construct(DateTimeImmutable $start, DateTimeImmutable $end, public bool $tentative = false)
    {
        $this->start = $start->getTimestamp();
        $this->end = $end->getTimestamp();

        if ($this->end <= $this->start) {
            throw new InvalidArgumentException('A busy block must end after it starts.');
        }
    }
}
