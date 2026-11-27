<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Everything the engine knows about one member: their busy blocks, and the window those blocks
 * are known to be complete for (the span of their last calendar sync). A slot outside that
 * window, with no block overlapping it, is Unknown for this member rather than Free.
 */
final readonly class MemberCalendar
{
    public ?int $coverageStart;

    public ?int $coverageEnd;

    /** @param list<BusyBlock> $blocks */
    public function __construct(
        public string $memberId,
        public array $blocks,
        ?DateTimeImmutable $coverageStart = null,
        ?DateTimeImmutable $coverageEnd = null,
    ) {
        if (($coverageStart === null) !== ($coverageEnd === null)) {
            throw new InvalidArgumentException('A coverage window needs both ends or neither.');
        }

        $this->coverageStart = $coverageStart?->getTimestamp();
        $this->coverageEnd = $coverageEnd?->getTimestamp();

        if ($this->coverageStart !== null && $this->coverageEnd !== null && $this->coverageEnd <= $this->coverageStart) {
            throw new InvalidArgumentException('A coverage window must end after it starts.');
        }
    }

    public function covers(int $start, int $end): bool
    {
        return $this->coverageStart !== null
            && $this->coverageEnd !== null
            && $this->coverageStart <= $start
            && $end <= $this->coverageEnd;
    }
}
