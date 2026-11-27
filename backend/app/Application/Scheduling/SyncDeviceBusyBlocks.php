<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Domain\Scheduling\BusyBlock;
use App\Domain\Scheduling\BusySource;
use App\Domain\Shared\Clock;
use App\Models\User;
use DateTimeImmutable;

/**
 * PUT /me/busy-blocks: the mobile app's calendar sync. The window is authoritative - every
 * device block of this user overlapping it is replaced by the uploaded set, and the window
 * becomes the span the engine treats as known. Blocks are clipped to the window rather than
 * refused, because a device event that started before the window opened is ordinary.
 */
final readonly class SyncDeviceBusyBlocks
{
    public function __construct(private BusyBlockRepository $blocks, private Clock $clock) {}

    /** @param list<BusyBlock> $uploaded */
    public function execute(User $actor, DateTimeImmutable $windowStart, DateTimeImmutable $windowEnd, array $uploaded): BusySchedule
    {
        $from = $windowStart->getTimestamp();
        $to = $windowEnd->getTimestamp();

        $clipped = [];

        foreach ($uploaded as $block) {
            $start = max($block->start, $from);
            $end = min($block->end, $to);

            if ($end <= $start) {
                continue;
            }

            $clipped[] = new BusyBlock(new DateTimeImmutable('@'.$start), new DateTimeImmutable('@'.$end), $block->tentative);
        }

        $now = $this->clock->now();

        $this->blocks->replaceWindow($actor->id, BusySource::Device, $windowStart, $windowEnd, $clipped, $now);

        return $this->blocks->scheduleFor($actor->id, BusySource::Device, $now);
    }
}
