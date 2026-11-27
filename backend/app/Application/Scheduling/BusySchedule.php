<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use DateTimeImmutable;

/**
 * A user's own busy data for one source: the window their last sync covered, and the blocks.
 * Only ever built for, and returned to, the user it belongs to.
 */
final readonly class BusySchedule
{
    /** @param list<BusyBlockView> $blocks */
    public function __construct(
        public string $source,
        public ?DateTimeImmutable $windowStart,
        public ?DateTimeImmutable $windowEnd,
        public ?DateTimeImmutable $syncedAt,
        public array $blocks,
    ) {}
}
