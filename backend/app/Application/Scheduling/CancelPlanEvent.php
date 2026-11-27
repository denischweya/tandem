<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Application\Plans\PlanNotEditable;
use App\Application\Plans\PlanNotVisible;
use App\Application\Plans\PlanRepository;
use App\Application\Plans\RecordActivity;
use App\Domain\Plans\ActivityType;
use App\Domain\Plans\Capability;
use App\Domain\Plans\PlanPermissions;
use App\Domain\Plans\PlanStatus;
use App\Domain\Scheduling\EventStatus;
use App\Domain\Shared\Clock;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * DELETE /plans/{plan}/event: the organiser un-confirms the Plan's time. The row is kept with
 * status `cancelled` (history, and a future calendar projection's delete), the Plan's `event`
 * reads null again, and a later confirm creates a fresh event. Idempotent: cancelling when
 * nothing is confirmed is a success that records nothing.
 */
final readonly class CancelPlanEvent
{
    public function __construct(
        private PlanRepository $plans,
        private SchedulingRepository $scheduling,
        private RecordActivity $activity,
        private Clock $clock,
    ) {}

    /**
     * @throws PlanNotVisible
     * @throws AuthorizationException
     * @throws PlanNotEditable
     */
    public function execute(User $actor, string $planId): void
    {
        $context = $this->plans->findVisibleTo($planId, $actor->id);

        if (! PlanPermissions::allows($context->role, Capability::CreateEvent)) {
            throw new AuthorizationException;
        }

        if ($context->plan->status !== PlanStatus::Active->value) {
            throw new PlanNotEditable;
        }

        DB::transaction(function () use ($actor, $planId): void {
            $event = $this->scheduling->lockConfirmedEvent($planId);

            if ($event === null) {
                return;
            }

            $event->status = EventStatus::Cancelled->value;
            $event->cancelled_at = Carbon::instance($this->clock->now());
            $event->save();

            $this->activity->execute($planId, $actor->id, ActivityType::EventCancelled, RecordActivity::SUBJECT_EVENT, $event->id, []);
        });
    }
}
