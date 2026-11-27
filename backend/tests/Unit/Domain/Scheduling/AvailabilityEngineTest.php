<?php

declare(strict_types=1);

use App\Domain\Scheduling\AvailabilityEngine;
use App\Domain\Scheduling\AvailabilityQuery;
use App\Domain\Scheduling\BusyBlock;
use App\Domain\Scheduling\MemberCalendar;
use App\Domain\Scheduling\PartOfDay;
use App\Domain\Scheduling\SlotCandidate;
use App\Domain\Scheduling\TimeOfDayWindow;

// Pure unit tests: no TestCase, no container, no database (tests/Pest.php binds TestCase to
// Feature only). Blueprint §121's availability cases and §122's invariants, against the engine.

function engineUtc(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('UTC'));
}

/** @param list<BusyBlock> $blocks */
function engineSynced(string $id, array $blocks = [], string $from = '2026-01-01T00:00:00Z', string $to = '2027-12-31T00:00:00Z'): MemberCalendar
{
    return new MemberCalendar($id, $blocks, engineUtc($from), engineUtc($to));
}

function engineBusy(string $start, string $end, bool $tentative = false): BusyBlock
{
    return new BusyBlock(engineUtc($start), engineUtc($end), $tentative);
}

/**
 * @param  list<MemberCalendar>  $members
 * @param  list<string>  $dates
 * @param  list<TimeOfDayWindow>|null  $windows
 * @return list<SlotCandidate>
 */
function engineRank(array $members, array $dates = ['2026-12-05'], ?array $windows = null, int $duration = 60, string $tz = 'UTC', int $limit = 10, string $now = '2026-11-27T00:00:00Z'): array
{
    return (new AvailabilityEngine)->rank(new AvailabilityQuery(
        $dates,
        $windows ?? [TimeOfDayWindow::fromStrings('18:00', '22:00')],
        $duration,
        new DateTimeZone($tz),
        $members,
        engineUtc($now),
        $limit,
    ));
}

/**
 * @param  list<SlotCandidate>  $slots
 * @return list<string>
 */
function engineStarts(array $slots): array
{
    return array_map(fn (SlotCandidate $s): string => $s->start->format('Y-m-d\TH:i\Z'), $slots);
}

it('offers the earliest non-overlapping slots at 100 when everyone is free', function (): void {
    $slots = engineRank([engineSynced('a'), engineSynced('b')]);

    expect(engineStarts($slots))->toBe(['2026-12-05T18:00Z', '2026-12-05T19:00Z', '2026-12-05T20:00Z', '2026-12-05T21:00Z']);
    expect($slots[0]->score)->toBe(100);
    expect([$slots[0]->freeCount, $slots[0]->maybeCount, $slots[0]->busyCount, $slots[0]->unknownCount])->toBe([2, 0, 0, 0]);
});

it('counts a member with no synced data as unknown, never as free', function (): void {
    $slots = engineRank([engineSynced('a'), engineSynced('b'), engineSynced('c'), new MemberCalendar('never-synced', [])]);

    expect([$slots[0]->freeCount, $slots[0]->unknownCount])->toBe([3, 1]);
    // (3 x 4 + 1 x 1) / 16 = 81.25
    expect($slots[0]->score)->toBe(81);
});

it('counts a member as unknown outside their synced window and free inside it', function (): void {
    $partial = engineSynced('a', [], '2026-12-05T00:00:00Z', '2026-12-05T19:30:00Z');

    $slots = engineRank([$partial], limit: 20, duration: 30);

    $byStart = [];
    foreach ($slots as $slot) {
        $byStart[$slot->start->format('H:i')] = $slot->unknownCount;
    }

    expect($byStart['18:00'])->toBe(0);
    expect($byStart['19:00'])->toBe(0);
    expect($byStart['19:30'])->toBe(1);
});

it('ranks a slot where everyone is free above one where somebody is busy', function (): void {
    $slots = engineRank([engineSynced('a', [engineBusy('2026-12-05T18:00:00Z', '2026-12-05T20:00:00Z')]), engineSynced('b')]);

    expect($slots[0]->start->format('H:i'))->toBe('20:00');
    expect($slots[0]->score)->toBe(100);
    // The 18:00 and 19:00 slots survive, ranked last, with the busy member counted.
    $last = $slots[count($slots) - 1];
    expect([$last->busyCount, $last->score])->toBe([1, 50]);
});

it('treats a block that only touches a slot boundary as no conflict', function (): void {
    $slots = engineRank(
        [engineSynced('a', [engineBusy('2026-12-05T17:00:00Z', '2026-12-05T18:00:00Z'), engineBusy('2026-12-05T19:00:00Z', '2026-12-05T20:00:00Z')])],
        windows: [TimeOfDayWindow::fromStrings('18:00', '19:00')],
    );

    expect(engineStarts($slots))->toBe(['2026-12-05T18:00Z']);
    expect($slots[0]->freeCount)->toBe(1);
});

it('treats a partial overlap of a single minute as busy', function (): void {
    $slots = engineRank(
        [engineSynced('a', [engineBusy('2026-12-05T18:59:00Z', '2026-12-05T19:10:00Z')]), engineSynced('b')],
        windows: [TimeOfDayWindow::fromStrings('18:00', '19:00')],
    );

    expect($slots[0]->busyCount)->toBe(1);
});

it('counts a tentative block as maybe, between free and busy', function (): void {
    $slots = engineRank(
        [engineSynced('a', [engineBusy('2026-12-05T18:00:00Z', '2026-12-05T19:00:00Z', tentative: true)]), engineSynced('b')],
        windows: [TimeOfDayWindow::fromStrings('18:00', '19:00')],
    );

    expect([$slots[0]->maybeCount, $slots[0]->freeCount, $slots[0]->score])->toBe([1, 1, 75]);
});

it('drops a slot where every member is busy, and returns nothing when no overlap exists', function (): void {
    $slots = engineRank(
        [engineSynced('a', [engineBusy('2026-12-05T00:00:00Z', '2026-12-06T00:00:00Z')]), engineSynced('b', [engineBusy('2026-12-05T00:00:00Z', '2026-12-06T00:00:00Z')])],
    );

    expect($slots)->toBe([]);
});

it('never offers a slot that has already started', function (): void {
    $slots = engineRank([engineSynced('a')], now: '2026-12-05T19:10:00Z');

    expect($slots[0]->start->format('H:i'))->toBe('19:15');
});

it('honours a busy block that crosses midnight', function (): void {
    $slots = engineRank(
        [engineSynced('a', [engineBusy('2026-12-04T23:00:00Z', '2026-12-05T01:00:00Z')]), engineSynced('b')],
        windows: [TimeOfDayWindow::fromStrings('00:00', '02:00')],
    );

    expect($slots[0]->start->format('H:i'))->toBe('01:00');
    expect($slots[0]->busyCount)->toBe(0);
});

it('treats an all-day busy block as busy for every window that day', function (): void {
    $slots = engineRank(
        [engineSynced('a', [engineBusy('2026-12-05T00:00:00Z', '2026-12-06T00:00:00Z')]), engineSynced('b')],
        windows: [PartOfDay::Morning->window(), PartOfDay::Evening->window()],
    );

    foreach ($slots as $slot) {
        expect($slot->busyCount)->toBe(1);
    }
});

it('interprets windows in the search timezone, and the instants do not depend on it', function (): void {
    $nairobi = engineRank([engineSynced('a')], tz: 'Africa/Nairobi', limit: 1);

    // 18:00 in Nairobi (UTC+3) is 15:00Z.
    expect($nairobi[0]->start->format(DATE_ATOM))->toBe('2026-12-05T15:00:00+00:00');
    expect($nairobi[0]->start->setTimezone(new DateTimeZone('Africa/Nairobi'))->getTimestamp())
        ->toBe($nairobi[0]->start->getTimestamp());
});

it('keeps every slot exactly its duration long across a spring-forward gap', function (): void {
    // Europe/London, 2026-03-29: 01:00 local jumps to 02:00. 00:00-04:00 local is 00:00Z-03:00Z.
    $slots = engineRank([engineSynced('a')], dates: ['2026-03-29'], windows: [TimeOfDayWindow::fromStrings('00:00', '04:00')], tz: 'Europe/London', now: '2026-03-01T00:00:00Z');

    expect(engineStarts($slots))->toBe(['2026-03-29T00:00Z', '2026-03-29T01:00Z', '2026-03-29T02:00Z']);

    foreach ($slots as $slot) {
        expect($slot->end->getTimestamp() - $slot->start->getTimestamp())->toBe(3600);
    }
});

it('searches the repeated hour on a fall-back day', function (): void {
    // Europe/London, 2026-10-25: 02:00 BST falls back to 01:00 GMT. 00:00-04:00 local is five hours.
    $slots = engineRank([engineSynced('a')], dates: ['2026-10-25'], windows: [TimeOfDayWindow::fromStrings('00:00', '04:00')], tz: 'Europe/London', now: '2026-10-01T00:00:00Z');

    expect($slots)->toHaveCount(5);
    expect($slots[0]->start->format(DATE_ATOM))->toBe('2026-10-24T23:00:00+00:00');
});

it('returns at most `limit` slots, none overlapping another', function (): void {
    $slots = engineRank([engineSynced('a')], dates: ['2026-12-05', '2026-12-06'], windows: [PartOfDay::AllDay->window()], duration: 90, limit: 5);

    expect($slots)->toHaveCount(5);

    foreach ($slots as $i => $a) {
        foreach ($slots as $j => $b) {
            if ($i !== $j) {
                expect($a->start < $b->end && $b->start < $a->end)->toBeFalse();
            }
        }
    }
});

it('breaks a score tie on fewer unknowns, then on the earlier start', function (): void {
    // 18:00: a free, b busy -> (4+0)/8 = 50. 19:00: b is past their synced window, so
    // a free, b unknown -> (4+1)/8 = 63. Unknown outranks busy.
    $b = engineSynced('b', [engineBusy('2026-12-05T18:00:00Z', '2026-12-05T19:00:00Z')], '2026-12-05T00:00:00Z', '2026-12-05T19:00:00Z');
    $slots = engineRank([engineSynced('a'), $b], windows: [TimeOfDayWindow::fromStrings('18:00', '20:00')], limit: 2);

    expect(engineStarts($slots))->toBe(['2026-12-05T19:00Z', '2026-12-05T18:00Z']);
    expect([$slots[0]->score, $slots[1]->score])->toBe([63, 50]);
});

it('holds its invariants over randomised calendars', function (): void {
    mt_srand(20261127);

    for ($run = 0; $run < 40; $run++) {
        $members = [];
        $hardByMember = [];

        for ($m = 0; $m < 4; $m++) {
            $blocks = [];

            for ($b = 0; $b < mt_rand(0, 6); $b++) {
                $start = engineUtc('2026-12-05T00:00:00Z')->modify('+'.(mt_rand(0, 95) * 15).' minutes');
                $end = $start->modify('+'.(mt_rand(1, 16) * 15).' minutes');
                $tentative = mt_rand(0, 3) === 0;
                $blocks[] = new BusyBlock($start, $end, $tentative);

                if (! $tentative) {
                    $hardByMember[$m][] = [$start->getTimestamp(), $end->getTimestamp()];
                }
            }

            $members[] = engineSynced("m{$m}", $blocks);
        }

        $slots = engineRank($members, windows: [PartOfDay::AllDay->window()], duration: mt_rand(1, 8) * 15, limit: 20);

        $previous = PHP_INT_MAX;

        foreach ($slots as $slot) {
            expect($slot->start < $slot->end)->toBeTrue();
            expect($slot->memberCount())->toBe(4);
            expect($slot->score)->toBeLessThanOrEqual($previous);
            $previous = $slot->score;

            // A candidate cannot be counted free for a member whose hard block overlaps it.
            $overlapping = 0;
            foreach ($hardByMember as $intervals) {
                foreach ($intervals as [$s, $e]) {
                    if ($s < $slot->end->getTimestamp() && $slot->start->getTimestamp() < $e) {
                        $overlapping++;

                        break;
                    }
                }
            }
            expect($slot->busyCount)->toBe($overlapping);
        }
    }
});

it('rejects a query the engine cannot honour', function (callable $build): void {
    expect($build)->toThrow(InvalidArgumentException::class);
})->with([
    'duration not a multiple of 15' => [fn () => engineRank([engineSynced('a')], duration: 20)],
    'duration under 15' => [fn () => engineRank([engineSynced('a')], duration: 0)],
    'duration over 12 hours' => [fn () => engineRank([engineSynced('a')], duration: 735)],
    'no members' => [fn () => engineRank([])],
    'no dates' => [fn () => engineRank([engineSynced('a')], dates: [])],
    'impossible date' => [fn () => engineRank([engineSynced('a')], dates: ['2026-02-30'])],
    'limit over 20' => [fn () => engineRank([engineSynced('a')], limit: 21)],
    'window ending before it starts' => [fn () => TimeOfDayWindow::fromStrings('20:00', '18:00')],
    'window off the quarter hour' => [fn () => TimeOfDayWindow::fromStrings('18:10', '19:00')],
    'block ending before it starts' => [fn () => engineBusy('2026-12-05T19:00:00Z', '2026-12-05T18:00:00Z')],
]);

it('maps each part of day onto its documented window', function (): void {
    expect(array_map(fn (PartOfDay $p): string => $p->window()->startString().'-'.$p->window()->endString(), PartOfDay::cases()))
        ->toBe(['08:00-12:00', '12:00-17:00', '17:00-22:00', '08:00-22:00']);
    expect(TimeOfDayWindow::fromStrings('21:00', '24:00')->endString())->toBe('24:00');
});
