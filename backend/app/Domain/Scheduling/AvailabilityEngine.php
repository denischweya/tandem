<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

use DateTimeImmutable;

/**
 * The availability engine (blueprint §21), pure: no clock, no I/O, no framework. Everything it
 * needs arrives in an AvailabilityQuery; everything it decides leaves as SlotCandidates.
 *
 * The algorithm, in blueprint §21's step order:
 *
 *   1-2. Busy intervals arrive as BusyBlocks, already absolute instants (UTC epoch seconds).
 *   3.   Hard constraints: a non-tentative block overlapping a slot makes its member Busy.
 *        Soft: a tentative block makes them Maybe. No block and inside their synced coverage
 *        window: Free. No block and outside it: Unknown - never Free.
 *   4.   Buffers: none yet - no member can set one until availability_rules has a writer.
 *   5-7. Candidates are generated per local date and per time-of-day window, every 15 minutes,
 *        each lasting exactly the requested duration (absolute time, so a slot spanning a DST
 *        change is still `duration` long) and ending no later than the window does. Window
 *        bounds are converted from local wall time to instants per date, so a window on a
 *        DST-change day is as long as the wall clock says, not as long as 24 hours would be.
 *   8.   Removed: slots starting before `now`, and slots where every member is Busy.
 *   9.   Scored 0-100: each member contributes Free 4, Maybe 2, Unknown 1, Busy 0, out of 4 per
 *        member. Ties break on fewer Busy, then fewer Unknown, then earlier start.
 *   10.  The top `limit`, chosen greedily so no two returned slots overlap - ten suggestions
 *        that are the same evening shifted by fifteen minutes each are one suggestion.
 */
final class AvailabilityEngine
{
    private const POINTS_FREE = 4;

    private const POINTS_MAYBE = 2;

    private const POINTS_UNKNOWN = 1;

    /** @return list<SlotCandidate> best first */
    public function rank(AvailabilityQuery $query): array
    {
        $duration = $query->durationMinutes * 60;
        $nowTs = $query->now->getTimestamp();

        $members = [];

        foreach ($query->members as $member) {
            $hard = [];
            $soft = [];

            foreach ($member->blocks as $block) {
                if ($block->tentative) {
                    $soft[] = [$block->start, $block->end];
                } else {
                    $hard[] = [$block->start, $block->end];
                }
            }

            $members[] = [$member, self::merge($hard), self::merge($soft)];
        }

        $scored = [];

        foreach (self::candidateStarts($query, $duration) as $start) {
            if ($start < $nowTs) {
                continue;
            }

            $end = $start + $duration;
            $counts = [
                MemberAvailability::Free->value => 0,
                MemberAvailability::Maybe->value => 0,
                MemberAvailability::Busy->value => 0,
                MemberAvailability::Unknown->value => 0,
            ];

            foreach ($members as [$member, $hard, $soft]) {
                $counts[self::availabilityOf($member, $hard, $soft, $start, $end)->value]++;
            }

            $total = count($members);

            if ($counts['busy'] === $total) {
                continue;
            }

            $points = $counts['free'] * self::POINTS_FREE
                + $counts['maybe'] * self::POINTS_MAYBE
                + $counts['unknown'] * self::POINTS_UNKNOWN;

            $scored[] = [
                'start' => $start,
                'end' => $end,
                'score' => (int) round(100 * $points / (self::POINTS_FREE * $total)),
                'counts' => $counts,
            ];
        }

        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['counts']['busy'], $a['counts']['unknown'], $a['start']]
            <=> [$a['score'], $b['counts']['busy'], $b['counts']['unknown'], $b['start']]);

        $chosen = [];

        foreach ($scored as $candidate) {
            foreach ($chosen as $picked) {
                if ($candidate['start'] < $picked['end'] && $picked['start'] < $candidate['end']) {
                    continue 2;
                }
            }

            $chosen[] = $candidate;

            if (count($chosen) === $query->limit) {
                break;
            }
        }

        return array_map(static fn (array $c): SlotCandidate => new SlotCandidate(
            new DateTimeImmutable('@'.$c['start']),
            new DateTimeImmutable('@'.$c['end']),
            $c['score'],
            $c['counts']['free'],
            $c['counts']['maybe'],
            $c['counts']['busy'],
            $c['counts']['unknown'],
        ), $chosen);
    }

    /**
     * Every candidate start instant, deduplicated (two overlapping windows would otherwise
     * propose the same slot twice) and ascending.
     *
     * @return list<int>
     */
    private static function candidateStarts(AvailabilityQuery $query, int $duration): array
    {
        $starts = [];
        $step = AvailabilityQuery::STEP_MINUTES * 60;

        foreach ($query->dates as $date) {
            $midnight = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $query->timezone);

            if ($midnight === false) {
                continue;
            }

            foreach ($query->windows as $window) {
                $windowStart = self::localInstant($midnight, $window->startMinute);
                $windowEnd = self::localInstant($midnight, $window->endMinute);

                for ($t = $windowStart; $t + $duration <= $windowEnd; $t += $step) {
                    $starts[$t] = true;
                }
            }
        }

        $list = array_keys($starts);
        sort($list);

        return $list;
    }

    /**
     * The instant at which local wall time reaches $minutes past $midnight's date. 1440 is the
     * next local midnight. A wall time that does not exist (inside a spring-forward gap) resolves
     * forward, past the gap, which is PHP's own rule and the useful one here.
     */
    private static function localInstant(DateTimeImmutable $midnight, int $minutes): int
    {
        if ($minutes === 1440) {
            return $midnight->modify('+1 day')->setTime(0, 0)->getTimestamp();
        }

        return $midnight->setTime(intdiv($minutes, 60), $minutes % 60)->getTimestamp();
    }

    /**
     * @param  list<array{int, int}>  $hard
     * @param  list<array{int, int}>  $soft
     */
    private static function availabilityOf(MemberCalendar $member, array $hard, array $soft, int $start, int $end): MemberAvailability
    {
        if (self::overlaps($hard, $start, $end)) {
            return MemberAvailability::Busy;
        }

        if (self::overlaps($soft, $start, $end)) {
            return MemberAvailability::Maybe;
        }

        return $member->covers($start, $end) ? MemberAvailability::Free : MemberAvailability::Unknown;
    }

    /**
     * Sorted, disjoint intervals. Touching intervals merge too: [10,11) and [11,12) are one
     * unbroken busy stretch for the purpose of "does anything overlap this slot".
     *
     * @param  list<array{int, int}>  $intervals
     * @return list<array{int, int}>
     */
    private static function merge(array $intervals): array
    {
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];

        foreach ($intervals as [$start, $end]) {
            $last = count($merged) - 1;

            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);

                continue;
            }

            $merged[] = [$start, $end];
        }

        return $merged;
    }

    /**
     * Binary search for the first interval ending after $start; it overlaps [start, end) iff it
     * also begins before $end. Half-open on both sides, so touching is not overlapping.
     *
     * @param  list<array{int, int}>  $intervals  sorted and disjoint
     */
    private static function overlaps(array $intervals, int $start, int $end): bool
    {
        $low = 0;
        $high = count($intervals);

        while ($low < $high) {
            $mid = intdiv($low + $high, 2);

            if ($intervals[$mid][1] <= $start) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low < count($intervals) && $intervals[$low][0] < $end;
    }
}
