<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Domain\Scheduling\BusySource;
use App\Domain\Shared\Clock;
use App\Models\User;

/** GET /me/busy-blocks: the caller's own device blocks that have not yet ended. */
final readonly class GetMyBusyBlocks
{
    public function __construct(private BusyBlockRepository $blocks, private Clock $clock) {}

    public function execute(User $actor): BusySchedule
    {
        return $this->blocks->scheduleFor($actor->id, BusySource::Device, $this->clock->now());
    }
}
