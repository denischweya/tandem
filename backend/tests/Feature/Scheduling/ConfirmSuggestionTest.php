<?php

declare(strict_types=1);

use App\Models\EventParticipant;
use App\Models\PlanActivity;
use App\Models\PlanEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

it('confirms a suggestion into the Plan\'s event, seeds participants from the answers, and records it', function (): void {
    [$plan, $owner, $admin, $planMember] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($admin))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'maybe'])->assertOk();
    withToken(bearerFor($planMember))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'available'])->assertOk();

    $response = withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm", ['location' => '  Luigi\'s  '])
        ->assertOk();

    $event = PlanEvent::query()->sole();

    $response->assertJsonPath('data.id', $plan->id)
        ->assertJsonPath('data.event', [
            'id' => $event->id,
            'title' => $plan->title,
            'starts_at' => $suggestion->starts_at->format(DATE_RFC3339_EXTENDED),
            'ends_at' => $suggestion->ends_at->format(DATE_RFC3339_EXTENDED),
            'timezone' => 'UTC',
            'location' => 'Luigi\'s',
            'suggestion_id' => $suggestion->id,
        ]);

    expect(EventParticipant::query()->where('event_id', $event->id)->pluck('status', 'user_id')->all())->toEqual([
        $owner->id => 'pending',
        $admin->id => 'tentative',
        $planMember->id => 'accepted',
    ]);

    $activity = PlanActivity::query()->where('activity_type', 'event.confirmed')->sole();
    expect([$activity->actor_id, $activity->subject_type, $activity->subject_id])->toBe([$owner->id, 'PlanEvent', $event->id]);

    // Every read of the Plan now carries the event, and the suggestion is marked confirmed.
    withToken(bearerFor($planMember))->getJson("/api/v1/plans/{$plan->id}")->assertJsonPath('data.event.id', $event->id);
    withToken(bearerFor($planMember))->getJson('/api/v1/plans')->assertJsonPath('data.0.event.id', $event->id);
    withToken(bearerFor($planMember))->getJson("/api/v1/plans/{$plan->id}/suggestions")->assertJsonPath('data.0.is_confirmed', true);
});

it('publishes a null event on a Plan with nothing confirmed', function (): void {
    [$plan, $owner] = schedulingPlan();

    withToken(bearerFor($owner))->getJson("/api/v1/plans/{$plan->id}")->assertOk()->assertJsonPath('data.event', null);
});

it('reschedules the existing event in place when another suggestion is confirmed', function (): void {
    [$plan, $owner, $admin] = schedulingPlan();
    $first = suggestionFor($plan, $owner);

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$first->id}/confirm", ['location' => 'Home'])->assertOk();
    $eventId = PlanEvent::query()->sole()->id;

    $second = suggestionFor($plan, $owner, now('UTC')->addDays(9)->setTime(12, 0)->toIso8601String());

    // Location omitted: kept.
    withToken(bearerFor($admin))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$second->id}/confirm")
        ->assertOk()
        ->assertJsonPath('data.event.id', $eventId)
        ->assertJsonPath('data.event.starts_at', $second->starts_at->format(DATE_RFC3339_EXTENDED))
        ->assertJsonPath('data.event.location', 'Home');

    expect(PlanEvent::query()->count())->toBe(1);
    expect(PlanActivity::query()->where('activity_type', 'event.rescheduled')->count())->toBe(1);

    // An explicit null clears the location.
    withToken(bearerFor($admin))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$second->id}/confirm", ['location' => null])
        ->assertOk()
        ->assertJsonPath('data.event.location', null);
});

it('treats re-confirming the same suggestion with nothing changed as a quiet success', function (): void {
    [$plan, $owner] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm")->assertOk();
    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm")->assertOk();

    expect(PlanActivity::query()->whereIn('activity_type', ['event.confirmed', 'event.rescheduled'])->count())->toBe(1);
});

it('cancels the confirmed event, idempotently, and a later confirm starts a fresh one', function (): void {
    [$plan, $owner] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm")->assertOk();
    $first = PlanEvent::query()->sole();

    withToken(bearerFor($owner))->deleteJson("/api/v1/plans/{$plan->id}/event")->assertNoContent();
    withToken(bearerFor($owner))->deleteJson("/api/v1/plans/{$plan->id}/event")->assertNoContent();

    expect($first->fresh()?->status)->toBe('cancelled');
    expect($first->fresh()?->cancelled_at)->not->toBeNull();
    expect(PlanActivity::query()->where('activity_type', 'event.cancelled')->count())->toBe(1);

    withToken(bearerFor($owner))->getJson("/api/v1/plans/{$plan->id}")->assertJsonPath('data.event', null);

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm")
        ->assertOk()
        ->assertJsonPath('data.event.suggestion_id', $suggestion->id);

    expect(PlanEvent::query()->count())->toBe(2);
    expect(PlanEvent::query()->where('status', 'confirmed')->sole()->id)->not->toBe($first->id);
});

it('lets only the organiser role confirm or cancel', function (): void {
    [$plan, $owner, , $planMember] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($planMember))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm")->assertForbidden();
    withToken(bearerFor($planMember))->deleteJson("/api/v1/plans/{$plan->id}/event")->assertForbidden();

    expect(PlanEvent::query()->count())->toBe(0);
});

it('refuses to confirm a stale suggestion', function (): void {
    [$plan, $owner] = schedulingPlan();
    $stale = suggestionFor($plan, $owner);
    suggestionFor($plan, $owner);

    $response = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$stale->id}/confirm");

    expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"That suggestion is no longer available."}']);
});

it('refuses confirm and cancel on an archived Plan with 409', function (): void {
    [$plan, $owner] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);
    $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    foreach ([
        ['POST', "/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm"],
        ['DELETE', "/api/v1/plans/{$plan->id}/event"],
    ] as [$method, $uri]) {
        $response = withToken(bearerFor($owner))->json($method, $uri);

        expect([$response->getStatusCode(), $response->getContent()])->toBe([409, '{"message":"This Plan has been archived."}']);
    }
});

it('lets an unverified owner confirm and cancel - verification gates nothing', function (): void {
    [$plan, $owner] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);
    $owner->forceFill(['email_verified_at' => null])->save();

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm")->assertOk();
    withToken(bearerFor($owner))->deleteJson("/api/v1/plans/{$plan->id}/event")->assertNoContent();
});

it('validates the location', function (): void {
    [$plan, $owner] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm", ['location' => str_repeat('a', 256)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('location');
});

it('enforces one confirmed event per Plan in the database', function (): void {
    [$plan, $owner] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/confirm")->assertOk();

    $duplicate = new PlanEvent;
    $duplicate->plan_id = $plan->id;
    $duplicate->title = 'Second';
    $duplicate->starts_at = Carbon::now()->addDay();
    $duplicate->ends_at = Carbon::now()->addDay()->addHour();
    $duplicate->timezone = 'UTC';
    $duplicate->all_day = false;
    $duplicate->status = 'confirmed';

    expect(fn () => $duplicate->save())->toThrow(QueryException::class);
});
