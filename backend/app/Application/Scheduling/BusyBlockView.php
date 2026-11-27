<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use DateTimeImmutable;

final readonly class BusyBlockView
{
    public function __construct(
        public string $id,
        public string $source,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public bool $tentative,
    ) {}
}
