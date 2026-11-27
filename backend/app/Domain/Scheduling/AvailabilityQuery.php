<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The engine's whole input. Validated here as well as at the HTTP edge, because the engine is
 * reachable from more than one caller and its invariants should not depend on which one.
 */
final readonly class AvailabilityQuery
{
    public const MIN_DURATION = 15;

    public const MAX_DURATION = 720;

    public const STEP_MINUTES = 15;

    public const MAX_DATES = 31;

    public const MAX_LIMIT = 20;

    /**
     * @param  list<string>  $dates  local calendar dates, Y-m-d, in $timezone
     * @param  list<TimeOfDayWindow>  $windows  searched on every date
     * @param  list<MemberCalendar>  $members  every member being scheduled, synced or not
     */
    public function __construct(
        public array $dates,
        public array $windows,
        public int $durationMinutes,
        public DateTimeZone $timezone,
        public array $members,
        public DateTimeImmutable $now,
        public int $limit = 10,
    ) {
        if ($durationMinutes < self::MIN_DURATION || $durationMinutes > self::MAX_DURATION || $durationMinutes % self::STEP_MINUTES !== 0) {
            throw new InvalidArgumentException('Duration must be 15 to 720 minutes, in multiples of 15.');
        }

        if ($dates === [] || count($dates) > self::MAX_DATES) {
            throw new InvalidArgumentException('Search between 1 and 31 dates.');
        }

        foreach ($dates as $date) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);

            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                throw new InvalidArgumentException("Not a Y-m-d date: {$date}");
            }
        }

        if ($windows === []) {
            throw new InvalidArgumentException('Search at least one time-of-day window.');
        }

        if ($members === []) {
            throw new InvalidArgumentException('Schedule at least one member.');
        }

        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('Return between 1 and 20 suggestions.');
        }
    }
}
