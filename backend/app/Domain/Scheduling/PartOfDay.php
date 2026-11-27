<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

/**
 * The named time-of-day presets a search may ask for, in the search's own timezone.
 *
 * AllDay is waking hours, 08:00-22:00, not midnight to midnight: a group of friends who are all
 * asleep at 03:00 are "free" in the narrowest sense, and an engine that suggested it would be
 * technically right and useless. A caller who really wants the small hours can say so with an
 * explicit time window.
 */
enum PartOfDay: string
{
    case Morning = 'morning';
    case Afternoon = 'afternoon';
    case Evening = 'evening';
    case AllDay = 'all_day';

    public function window(): TimeOfDayWindow
    {
        return match ($this) {
            self::Morning => new TimeOfDayWindow(8 * 60, 12 * 60),
            self::Afternoon => new TimeOfDayWindow(12 * 60, 17 * 60),
            self::Evening => new TimeOfDayWindow(17 * 60, 22 * 60),
            self::AllDay => new TimeOfDayWindow(8 * 60, 22 * 60),
        };
    }
}
