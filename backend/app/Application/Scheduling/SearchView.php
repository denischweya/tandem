<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use DateTimeImmutable;

final readonly class SearchView
{
    /**
     * @param  list<string>  $dates
     * @param  list<array{start: string, end: string}>  $windows
     * @param  list<SuggestionView>  $suggestions  best first
     */
    public function __construct(
        public string $id,
        public string $planId,
        public int $durationMinutes,
        public string $timezone,
        public array $dates,
        public array $windows,
        public int $memberCount,
        public int $membersWithData,
        public DateTimeImmutable $createdAt,
        public array $suggestions,
    ) {}
}
