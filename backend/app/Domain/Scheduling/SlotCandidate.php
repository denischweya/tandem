<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

use DateTimeImmutable;

/**
 * One ranked time the engine proposes. Counts only - never which member is which - so this
 * object can be shown to every member of the Plan without disclosing anyone's calendar.
 */
final readonly class SlotCandidate
{
    public function __construct(
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public int $score,
        public int $freeCount,
        public int $maybeCount,
        public int $busyCount,
        public int $unknownCount,
    ) {}

    public function memberCount(): int
    {
        return $this->freeCount + $this->maybeCount + $this->busyCount + $this->unknownCount;
    }
}
