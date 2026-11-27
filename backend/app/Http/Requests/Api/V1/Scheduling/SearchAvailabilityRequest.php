<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Scheduling;

use App\Application\Scheduling\SearchSpec;
use App\Domain\Scheduling\PartOfDay;
use App\Domain\Scheduling\TimeOfDayWindow;
use App\Http\Rules\IanaTimeZone;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

// Dates are given one of two ways - an explicit `dates` list, or an inclusive
// `date_from`..`date_to` range - and time of day one of two ways: named `parts_of_day`, or
// explicit `time_windows`. Neither time field: parts_of_day = [all_day] (08:00-22:00).
final class SearchAvailabilityRequest extends FormRequest
{
    public const MAX_DATES = 31;

    // How far ahead a search may look, in days.
    public const HORIZON_DAYS = 365;

    private const TIME = '/^([01]\d|2[0-3]):(00|15|30|45)$/';

    private const END_TIME = '/^(([01]\d|2[0-3]):(00|15|30|45)|24:00)$/';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:720', 'multiple_of:15'],
            'timezone' => ['sometimes', 'string', new IanaTimeZone],
            'dates' => ['required_without:date_from', 'prohibits:date_from,date_to', 'array', 'min:1', 'max:'.self::MAX_DATES],
            'dates.*' => ['string', 'date_format:Y-m-d', 'distinct'],
            'date_from' => ['required_without:dates', 'string', 'date_format:Y-m-d'],
            'date_to' => ['required_with:date_from', 'string', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'parts_of_day' => ['sometimes', 'prohibits:time_windows', 'array', 'min:1', 'max:4'],
            'parts_of_day.*' => ['string', 'distinct', 'in:morning,afternoon,evening,all_day'],
            'time_windows' => ['sometimes', 'array', 'min:1', 'max:6'],
            'time_windows.*' => ['array:start,end'],
            'time_windows.*.start' => ['required', 'string', 'regex:'.self::TIME],
            'time_windows.*.end' => ['required', 'string', 'regex:'.self::END_TIME],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $dates = $this->resolvedDates();

            if (count($dates) > self::MAX_DATES) {
                $validator->errors()->add('date_to', 'A date range may cover at most '.self::MAX_DATES.' days.');

                return;
            }

            // Measured against UTC with a day of slack either side, so that "today" in any
            // timezone on Earth is accepted; slots already in the past are dropped by the engine.
            $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
            $earliest = $today->modify('-1 day')->format('Y-m-d');
            $latest = $today->modify('+'.self::HORIZON_DAYS.' days')->format('Y-m-d');

            foreach ($dates as $date) {
                if ($date < $earliest || $date > $latest) {
                    $validator->errors()->add($this->has('dates') ? 'dates' : 'date_from', 'Dates must fall between today and '.self::HORIZON_DAYS.' days from now.');

                    return;
                }
            }

            foreach ($this->timeWindowInput() as $index => $window) {
                try {
                    TimeOfDayWindow::fromStrings($window['start'], $window['end']);
                } catch (InvalidArgumentException) {
                    $validator->errors()->add("time_windows.{$index}.end", 'A time window must end after it starts, on the same day.');
                }
            }
        }];
    }

    public function spec(): SearchSpec
    {
        $windows = $this->timeWindowInput() === []
            ? array_map(fn (string $part): TimeOfDayWindow => PartOfDay::from($part)->window(), $this->partsOfDay())
            : array_map(fn (array $w): TimeOfDayWindow => TimeOfDayWindow::fromStrings($w['start'], $w['end']), $this->timeWindowInput());

        return new SearchSpec(
            dates: $this->resolvedDates(),
            windows: $windows,
            durationMinutes: $this->integer('duration_minutes'),
            timezone: $this->has('timezone') ? $this->string('timezone')->trim()->toString() : null,
            limit: $this->has('limit') ? $this->integer('limit') : 10,
        );
    }

    /** @return list<string> sorted, distinct */
    private function resolvedDates(): array
    {
        $dates = $this->input('dates');

        if (is_array($dates)) {
            $list = array_values(array_unique(array_filter($dates, 'is_string')));
            sort($list);

            return $list;
        }

        $from = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $this->string('date_from'), new DateTimeZone('UTC'));
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $this->string('date_to'), new DateTimeZone('UTC'));

        if ($from === false || $to === false) {
            return [];
        }

        $list = [];

        for ($day = $from; $day <= $to && count($list) <= self::MAX_DATES; $day = $day->modify('+1 day')) {
            $list[] = $day->format('Y-m-d');
        }

        return $list;
    }

    /** @return list<string> */
    private function partsOfDay(): array
    {
        $parts = $this->input('parts_of_day');

        return is_array($parts) && $parts !== []
            ? array_values(array_unique(array_filter($parts, 'is_string')))
            : [PartOfDay::AllDay->value];
    }

    /** @return list<array{start: string, end: string}> */
    private function timeWindowInput(): array
    {
        $windows = $this->input('time_windows');

        if (! is_array($windows)) {
            return [];
        }

        $out = [];

        foreach (array_values($windows) as $window) {
            if (is_array($window) && is_string($window['start'] ?? null) && is_string($window['end'] ?? null)) {
                $out[] = ['start' => $window['start'], 'end' => $window['end']];
            }
        }

        return $out;
    }
}
