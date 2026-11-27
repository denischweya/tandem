<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

use InvalidArgumentException;

/**
 * A local wall-clock window within one day, as minutes since local midnight: [start, end).
 *
 * end may be 1440 (24:00, the following midnight) but a window never crosses midnight - an
 * evening that runs past it is two windows on two dates. Both ends sit on a quarter hour, the
 * engine's step, so every candidate it generates starts on one.
 */
final readonly class TimeOfDayWindow
{
    public function __construct(public int $startMinute, public int $endMinute)
    {
        if ($startMinute < 0 || $endMinute > 1440 || $startMinute >= $endMinute) {
            throw new InvalidArgumentException('A time-of-day window must satisfy 00:00 <= start < end <= 24:00.');
        }

        if ($startMinute % 15 !== 0 || $endMinute % 15 !== 0) {
            throw new InvalidArgumentException('A time-of-day window must start and end on a quarter hour.');
        }
    }

    /** "HH:MM" both ends; "24:00" is accepted as an end only. */
    public static function fromStrings(string $start, string $end): self
    {
        return new self(self::minutes($start, false), self::minutes($end, true));
    }

    public function startString(): string
    {
        return self::format($this->startMinute);
    }

    public function endString(): string
    {
        return self::format($this->endMinute);
    }

    private static function minutes(string $value, bool $allowMidnightEnd): int
    {
        if ($allowMidnightEnd && $value === '24:00') {
            return 1440;
        }

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $m) !== 1) {
            throw new InvalidArgumentException("Not a HH:MM time: {$value}");
        }

        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    private static function format(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
