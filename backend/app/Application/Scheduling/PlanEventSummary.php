<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use DateTimeImmutable;

final readonly class PlanEventSummary
{
    public function __construct(
        public string $id,
        public string $title,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public string $timezone,
        public ?string $location,
        public ?string $suggestionId,
    ) {}
}
