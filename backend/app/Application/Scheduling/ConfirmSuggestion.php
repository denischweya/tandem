<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Application\Plans\PlanContext;
use App\Application\Plans\PlanNotEditable;
use App\Application\Plans\PlanNotVisible;
use App\Application\Plans\PlanRepository;
use App\Application\Plans\RecordActivity;
use App\Domain\Plans\ActivityType;
use App\Domain\Plans\Capability;
use App\Domain\Plans\PlanPermissions;
use App\Domain\Plans\PlanStatus;
use App\Domain\Scheduling\EventStatus;
use App\Domain\Scheduling\ParticipantStatus;
use App\Models\PlanEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * POST /plans/{plan}/suggestions/{suggestion}/confirm: the organiser's explicit confirm that
 * ADR 0008 makes the only way a suggestion becomes a Confirmed Plan Event - no poll ever picks
 * a winner on its own.
 *
 * Semantics, decided here:
 *  - No confirmed event yet: one is created (title = the Plan's title at confirm time) and
 *    `event.confirmed` is recorded.
 *  - A confirmed event already exists: it is RESCHEDULED in place - same row, new time - and
 *    `event.rescheduled` is recorded. In place rather than cancel-and-recreate so that a later
 *    calendar projection (event_calendar_targets) updates the external event instead of
 *    leaving a stale one behind. Confirming the suggestion it is already at, with no location
 *    change, is a no-op success.
 *  - `location`: omitted keeps the event's current location (null for a new event); an
 *    explicit null clears it.
 *  - Participants are every active member at confirm time, each seeded from their response to
 *    this suggestion (Available -> accepted, Maybe -> tentative, Unavailable -> declined,
 *    no answer -> pending), and re-seeded on every reschedule.
 */
final readonly class ConfirmSuggestion
{
    public function __construct(
        private PlanRepository $plans,
        private SchedulingRepository $scheduling,
        private RecordActivity $activity,
    ) {}

    /**
     * @param  bool  $locationGiven  whether the request carried a `location` key at all
     *
     * @throws PlanNotVisible
     * @throws AuthorizationException
     * @throws PlanNotEditable
     * @throws AvailabilitySuggestionNotFound
     */
    public function execute(User $actor, string $planId, string $suggestionId, bool $locationGiven, ?string $location): PlanContext
    {
        $context = $this->plans->findVisibleTo($planId, $actor->id);

        if (! PlanPermissions::allows($context->role, Capability::CreateEvent)) {
            throw new AuthorizationException;
        }

        if ($context->plan->status !== PlanStatus::Active->value) {
            throw new PlanNotEditable;
        }

        $suggestion = $this->scheduling->currentSuggestion($planId, $suggestionId)
            ?? throw new AvailabilitySuggestionNotFound;

        $timezone = $suggestion->search->timezone;

        DB::transaction(function () use ($actor, $context, $suggestion, $timezone, $locationGiven, $location): void {
            $event = $this->scheduling->lockConfirmedEvent($context->plan->id);
            $rescheduling = $event !== null;

            if ($event === null) {
                $event = new PlanEvent;
                $event->plan_id = $context->plan->id;
                $event->created_by = $actor->id;
                $event->title = $context->plan->title;
                $event->all_day = false;
                $event->status = EventStatus::Confirmed->value;
                $event->location = $location;
            } elseif ($locationGiven) {
                $event->location = $location;
            }

            $event->suggestion_id = $suggestion->id;
            $event->starts_at = $suggestion->starts_at;
            $event->ends_at = $suggestion->ends_at;
            $event->timezone = $timezone;

            if ($rescheduling && ! $event->isDirty()) {
                return;
            }

            $event->save();

            $responses = $this->scheduling->responsesFor($context->plan->id, $suggestion->id);
            $statuses = [];

            foreach ($this->scheduling->activeMemberIds($context->plan->id) as $userId) {
                $statuses[$userId] = ParticipantStatus::fromResponse($responses[$userId] ?? null);
            }

            $this->scheduling->replaceParticipants($event->id, $statuses);

            $this->activity->execute(
                $context->plan->id,
                $actor->id,
                $rescheduling ? ActivityType::EventRescheduled : ActivityType::EventConfirmed,
                RecordActivity::SUBJECT_EVENT,
                $event->id,
                [
                    'starts_at' => $event->starts_at->format(DATE_RFC3339_EXTENDED),
                    'ends_at' => $event->ends_at->format(DATE_RFC3339_EXTENDED),
                ],
            );
        });

        return $this->plans->findVisibleTo($planId, $actor->id);
    }
}
