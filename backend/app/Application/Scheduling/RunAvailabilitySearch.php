<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Application\Plans\PlanNotEditable;
use App\Application\Plans\PlanNotVisible;
use App\Application\Plans\PlanRepository;
use App\Domain\Plans\Capability;
use App\Domain\Plans\PlanPermissions;
use App\Domain\Plans\PlanStatus;
use App\Domain\Scheduling\AvailabilityEngine;
use App\Domain\Scheduling\AvailabilityQuery;
use App\Domain\Scheduling\MemberCalendar;
use App\Domain\Scheduling\TimeOfDayWindow;
use App\Domain\Shared\Clock;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * POST /plans/{plan}/availability-searches. Owner or admin (Capability::CreateEvent): a search
 * replaces the suggestion list every member sees, which is an organiser's call.
 *
 * Every active member is scheduled. Their busy blocks feed the engine, which returns counts
 * only. People invited to the Plan who have not answered yet are scheduled too, always as
 * Unknown: they were asked, so a count that left them out ("2 of 2 free") would overstate the
 * slot, and their calendars are never read before they join; the search and its ranked suggestions are stored, and the newest search is "the"
 * suggestion list for the Plan - responses to an older search's suggestions stop counting.
 */
final readonly class RunAvailabilitySearch
{
    public function __construct(
        private PlanRepository $plans,
        private SchedulingRepository $scheduling,
        private BusyBlockRepository $busyBlocks,
        private AvailabilityEngine $engine,
        private Clock $clock,
    ) {}

    /**
     * @throws PlanNotVisible
     * @throws AuthorizationException
     * @throws PlanNotEditable
     */
    public function execute(User $actor, string $planId, SearchSpec $spec): SearchView
    {
        $context = $this->plans->findVisibleTo($planId, $actor->id);

        if (! PlanPermissions::allows($context->role, Capability::CreateEvent)) {
            throw new AuthorizationException;
        }

        if ($context->plan->status !== PlanStatus::Active->value) {
            throw new PlanNotEditable;
        }

        $timezone = $spec->timezone ?? $context->plan->timezone;
        $zone = new DateTimeZone($timezone);
        $memberIds = $this->scheduling->activeMemberIds($planId);

        $dates = $spec->dates;
        sort($dates);
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $dates[0], $zone);
        $last = DateTimeImmutable::createFromFormat('!Y-m-d', $dates[count($dates) - 1], $zone);

        // The engine only needs blocks that could overlap a candidate; a day either side
        // absorbs any timezone offset without having to reason about it.
        $calendars = $this->busyBlocks->calendarsFor(
            $memberIds,
            ($first === false ? $this->clock->now() : $first)->modify('-1 day'),
            ($last === false ? $this->clock->now() : $last)->modify('+2 days'),
        );

        // Pending invitees take part with no blocks and no coverage window, which the engine
        // reads as Unknown for every candidate. They are not "members with data".
        $invitees = array_map(
            fn (string $id): MemberCalendar => new MemberCalendar($id, []),
            $this->scheduling->invitedMemberIds($planId),
        );

        $candidates = $this->engine->rank(new AvailabilityQuery(
            $dates,
            $spec->windows,
            $spec->durationMinutes,
            $zone,
            [...$calendars, ...$invitees],
            $this->clock->now(),
            $spec->limit,
        ));

        $membersWithData = count(array_filter($calendars, fn ($calendar) => $calendar->coverageStart !== null || $calendar->blocks !== []));

        $parameters = [
            'dates' => $dates,
            'windows' => array_map(fn (TimeOfDayWindow $w): array => ['start' => $w->startString(), 'end' => $w->endString()], $spec->windows),
        ];

        $searchId = DB::transaction(fn (): string => $this->scheduling->storeSearch(
            $planId,
            $actor->id,
            $spec->durationMinutes,
            $timezone,
            $parameters,
            count($memberIds) + count($invitees),
            $membersWithData,
            $candidates,
        ));

        return $this->scheduling->searchView($searchId, $actor->id);
    }
}
