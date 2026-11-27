<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Domain\Scheduling\BusyBlock;
use App\Domain\Scheduling\BusySource;
use App\Domain\Scheduling\MemberCalendar;
use DateTimeImmutable;

interface BusyBlockRepository
{
    /**
     * Atomically replace every $source block of $userId that overlaps [windowStart, windowEnd)
     * with $blocks, and record that window as the source's sync coverage.
     *
     * @param  list<BusyBlock>  $blocks  already clipped to the window
     */
    public function replaceWindow(string $userId, BusySource $source, DateTimeImmutable $windowStart, DateTimeImmutable $windowEnd, array $blocks, DateTimeImmutable $syncedAt): void;

    /**
     * Deletes every block of $source the user has and the sync cursor recording its coverage,
     * so the engine counts them as unknown again rather than free.
     */
    public function forget(string $userId, BusySource $source): void;

    /** The user's own blocks of $source that end after $after, earliest first. */
    public function scheduleFor(string $userId, BusySource $source, DateTimeImmutable $after): BusySchedule;

    /**
     * One MemberCalendar per user id, in the given order, holding every block of theirs that
     * overlaps [from, to) and the device sync coverage window, if they ever synced.
     *
     * @param  list<string>  $userIds
     * @return list<MemberCalendar>
     */
    public function calendarsFor(array $userIds, DateTimeImmutable $from, DateTimeImmutable $to): array;
}
