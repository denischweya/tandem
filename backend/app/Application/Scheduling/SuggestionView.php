<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use DateTimeImmutable;

/**
 * One suggested time as every member of the Plan sees it: the engine's counts, the members'
 * response tally, and the viewer's own response. No field names, or can be joined back to,
 * any individual member's calendar.
 */
final readonly class SuggestionView
{
    public function __construct(
        public string $id,
        public string $searchId,
        public int $rank,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public int $score,
        public int $freeCount,
        public int $maybeCount,
        public int $busyCount,
        public int $unknownCount,
        public int $memberCount,
        public int $availableResponses,
        public int $maybeResponses,
        public int $unavailableResponses,
        public ?string $viewerResponse,
        public bool $isConfirmed,
    ) {}
}
