<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Domain\Scheduling\TimeOfDayWindow;

/** A validated availability-search request. A null timezone means "the Plan's own". */
final readonly class SearchSpec
{
    /**
     * @param  list<string>  $dates  Y-m-d
     * @param  list<TimeOfDayWindow>  $windows
     */
    public function __construct(
        public array $dates,
        public array $windows,
        public int $durationMinutes,
        public ?string $timezone,
        public int $limit,
    ) {}
}
