<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent;

use App\Application\Scheduling\BusyBlockRepository;
use App\Application\Scheduling\BusyBlockView;
use App\Application\Scheduling\BusySchedule;
use App\Domain\Scheduling\BusyBlock;
use App\Domain\Scheduling\BusySource;
use App\Domain\Scheduling\MemberCalendar;
use App\Models\ManualBusyBlock;
use App\Models\SyncCursor;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class EloquentBusyBlockRepository implements BusyBlockRepository
{
    /** The most blocks a schedule read returns; the upload limit keeps a real user far below. */
    private const READ_CAP = 5000;

    public function forget(string $userId, BusySource $source): void
    {
        DB::transaction(function () use ($userId, $source): void {
            ManualBusyBlock::query()->where('user_id', $userId)->where('source', $source->value)->delete();
            SyncCursor::query()->where('user_id', $userId)->where('source', $source->value)->delete();
        });
    }

    public function replaceWindow(string $userId, BusySource $source, DateTimeImmutable $windowStart, DateTimeImmutable $windowEnd, array $blocks, DateTimeImmutable $syncedAt): void
    {
        // The window arrives with whatever offset the client sent. Both the query bindings and
        // the datetime casts below format instants as a bare 'Y-m-d H:i:s', dropping the offset,
        // and Postgres then reads that wall time as UTC - so a +03:00 window was stored and
        // matched three hours late. Normalising to UTC first makes the wall time the instant.
        $utc = new DateTimeZone('UTC');
        $windowStart = $windowStart->setTimezone($utc);
        $windowEnd = $windowEnd->setTimezone($utc);

        DB::transaction(function () use ($userId, $source, $windowStart, $windowEnd, $blocks, $syncedAt): void {
            // Overlapping, not contained: a stored block straddling the window edge belongs to
            // the device's current view of that span, which the upload has just restated.
            ManualBusyBlock::query()
                ->where('user_id', $userId)
                ->where('source', $source->value)
                ->where('starts_at', '<', $windowEnd)
                ->where('ends_at', '>', $windowStart)
                ->delete();

            $now = Carbon::instance($syncedAt);
            $rows = array_map(fn (BusyBlock $block): array => [
                'id' => (string) Str::uuid7(),
                'user_id' => $userId,
                'source' => $source->value,
                'starts_at' => Carbon::createFromTimestampUTC($block->start),
                'ends_at' => Carbon::createFromTimestampUTC($block->end),
                'tentative' => $block->tentative,
                'created_at' => $now,
                'updated_at' => $now,
            ], $blocks);

            foreach (array_chunk($rows, 500) as $chunk) {
                ManualBusyBlock::query()->insert($chunk);
            }

            $cursor = SyncCursor::query()->where('user_id', $userId)->where('source', $source->value)->first() ?? new SyncCursor;
            $cursor->user_id = $userId;
            $cursor->source = $source->value;
            $cursor->window_start = Carbon::instance($windowStart);
            $cursor->window_end = Carbon::instance($windowEnd);
            $cursor->synced_at = $now;
            $cursor->save();
        });
    }

    public function scheduleFor(string $userId, BusySource $source, DateTimeImmutable $after): BusySchedule
    {
        $cursor = SyncCursor::query()->where('user_id', $userId)->where('source', $source->value)->first();

        $blocks = ManualBusyBlock::query()
            ->where('user_id', $userId)
            ->where('source', $source->value)
            ->where('ends_at', '>', $after)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(self::READ_CAP)
            ->get()
            ->map(fn (ManualBusyBlock $block): BusyBlockView => new BusyBlockView(
                $block->id,
                $block->source,
                $block->starts_at->toImmutable(),
                $block->ends_at->toImmutable(),
                $block->tentative,
            ))
            ->all();

        return new BusySchedule(
            $source->value,
            $cursor?->window_start->toImmutable(),
            $cursor?->window_end->toImmutable(),
            $cursor?->synced_at->toImmutable(),
            array_values($blocks),
        );
    }

    public function calendarsFor(array $userIds, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($userIds === []) {
            return [];
        }

        $blocksByUser = [];

        ManualBusyBlock::query()
            ->whereIn('user_id', $userIds)
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->orderBy('starts_at')
            ->each(function (ManualBusyBlock $block) use (&$blocksByUser): void {
                $blocksByUser[$block->user_id][] = new BusyBlock(
                    $block->starts_at->toImmutable(),
                    $block->ends_at->toImmutable(),
                    $block->tentative,
                );
            });

        $cursors = SyncCursor::query()
            ->whereIn('user_id', $userIds)
            ->where('source', BusySource::Device->value)
            ->get()
            ->keyBy('user_id');

        $calendars = [];

        foreach ($userIds as $userId) {
            $cursor = $cursors->get($userId);

            $calendars[] = new MemberCalendar(
                $userId,
                $blocksByUser[$userId] ?? [],
                $cursor?->window_start->toImmutable(),
                $cursor?->window_end->toImmutable(),
            );
        }

        return $calendars;
    }
}
