<?php

declare(strict_types=1);

use App\Application\Scheduling\BusyBlockRepository;
use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use App\Domain\Scheduling\BusyBlock;
use App\Domain\Scheduling\BusySource;
use App\Models\AvailabilitySearch;
use App\Models\AvailabilitySuggestion;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/**
 * Records a device sync for $user covering the whole of next week, with busy blocks given as
 * [startHour, endHour] on weekAhead()'s date (UTC).
 *
 * @param  list<array{int, int}>  $hours
 */
function syncedBusy(User $user, array $hours = [], bool $tentative = false): void
{
    $day = Carbon::parse(weekAhead().' 00:00:00', 'UTC')->toImmutable();

    app(BusyBlockRepository::class)->replaceWindow(
        $user->id,
        BusySource::Device,
        $day->modify('-7 days'),
        $day->modify('+7 days'),
        array_map(fn (array $h): BusyBlock => new BusyBlock($day->setTime($h[0], 0), $day->setTime($h[1], 0), $tentative), $hours),
        new DateTimeImmutable,
    );
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function eveningSearch(array $overrides = []): array
{
    return array_merge([
        'duration_minutes' => 60,
        'dates' => [weekAhead()],
        'time_windows' => [['start' => '17:00', 'end' => '22:00']],
    ], $overrides);
}

it('ranks the evening around a busy member and counts the unsynced one as unknown', function (): void {
    [$plan, $owner, $admin, $planMember] = schedulingPlan();

    syncedBusy($owner, [[18, 20]]);
    syncedBusy($admin);
    // $planMember never synced.

    $response = withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated();

    $response->assertJsonPath('data.plan_id', $plan->id)
        ->assertJsonPath('data.duration_minutes', 60)
        ->assertJsonPath('data.timezone', 'UTC')
        ->assertJsonPath('data.dates', [weekAhead()])
        ->assertJsonPath('data.time_windows', [['start' => '17:00', 'end' => '22:00']])
        ->assertJsonPath('data.member_count', 3)
        ->assertJsonPath('data.members_with_data', 2);

    $suggestions = $response->json('data.suggestions');
    $hours = array_map(fn (array $s): string => Carbon::parse($s['starts_at'])->format('H:i'), $suggestions);

    // 17:00, 20:00 and 21:00 have the owner and admin free and the member unknown:
    // (4 + 4 + 1) / 12 = 75. 18:00 and 19:00 have the owner busy: (0 + 4 + 1) / 12 = 42.
    expect($hours)->toBe(['17:00', '20:00', '21:00', '18:00', '19:00']);
    expect(array_column($suggestions, 'score'))->toBe([75, 75, 75, 42, 42]);
    expect(array_column($suggestions, 'rank'))->toBe([1, 2, 3, 4, 5]);
    expect([$suggestions[0]['free_count'], $suggestions[0]['busy_count'], $suggestions[0]['unknown_count'], $suggestions[0]['maybe_count']])->toBe([2, 0, 1, 0]);
    expect([$suggestions[3]['free_count'], $suggestions[3]['busy_count'], $suggestions[3]['unknown_count']])->toBe([1, 1, 1]);
    expect($suggestions[0]['responses'])->toBe(['available' => 0, 'maybe' => 0, 'unavailable' => 0]);
    expect($suggestions[0]['viewer_response'])->toBeNull();
    expect($suggestions[0]['is_confirmed'])->toBeFalse();

    expect(AvailabilitySearch::query()->count())->toBe(1);
    expect(AvailabilitySuggestion::query()->count())->toBe(5);
});

it('discloses counts only - no member id, no busy interval - to the organiser', function (): void {
    [$plan, $owner, $admin, $planMember] = schedulingPlan();

    syncedBusy($planMember, [[18, 20]]);

    $body = withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated()
        ->getContent();

    expect($body)->not->toContain($planMember->id);
    expect($body)->not->toContain($admin->id);
    expect(array_keys(json_decode((string) $body, true)['data']['suggestions'][0]))->toBe([
        'id', 'search_id', 'rank', 'starts_at', 'ends_at', 'score', 'member_count', 'free_count',
        'maybe_count', 'busy_count', 'unknown_count', 'responses', 'viewer_response', 'is_confirmed',
    ]);
});

it('counts a tentative block as maybe', function (): void {
    [$plan, $owner, $admin, $planMember] = schedulingPlan();

    syncedBusy($owner);
    syncedBusy($admin);
    syncedBusy($planMember, [[17, 22]], tentative: true);

    $first = withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated()
        ->json('data.suggestions.0');

    expect([$first['free_count'], $first['maybe_count'], $first['score']])->toBe([2, 1, 83]);
});

it('expands a date range, defaults to waking hours, and uses the Plan\'s own timezone', function (): void {
    [, $owner] = schedulingPlan();
    $plan = Plan::factory()->create(['owner_id' => $owner->id, 'timezone' => 'Africa/Nairobi']);
    member($plan, $owner, MemberRole::Owner, '2026-01-01T00:00:00+00:00');
    syncedBusy($owner);

    $response = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", [
        'duration_minutes' => 120,
        'date_from' => weekAhead(),
        'date_to' => weekAhead(2),
        'limit' => 3,
    ])->assertCreated();

    $response->assertJsonPath('data.timezone', 'Africa/Nairobi')
        ->assertJsonPath('data.dates', [weekAhead(), weekAhead(1), weekAhead(2)])
        ->assertJsonPath('data.time_windows', [['start' => '08:00', 'end' => '22:00']])
        ->assertJsonCount(3, 'data.suggestions');

    // 08:00 in Nairobi is 05:00Z.
    expect(Carbon::parse($response->json('data.suggestions.0.starts_at'))->utc()->format('Y-m-d H:i'))->toBe(weekAhead().' 05:00');
});

it('honours an explicit timezone and named parts of the day', function (): void {
    [$plan, $owner] = schedulingPlan();
    syncedBusy($owner);

    $response = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", [
        'duration_minutes' => 30,
        'dates' => [weekAhead()],
        'parts_of_day' => ['morning'],
        'timezone' => 'America/New_York',
        'limit' => 1,
    ])->assertCreated();

    $start = Carbon::parse($response->json('data.suggestions.0.starts_at'))->setTimezone('America/New_York');

    expect($start->format('Y-m-d H:i'))->toBe(weekAhead().' 08:00');
});

it('lets an admin search, and refuses a plain member with 403', function (): void {
    [$plan, , $admin, $planMember] = schedulingPlan();

    withToken(bearerFor($admin))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())->assertCreated();

    withToken(bearerFor($planMember))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertForbidden();
});

it('answers a non-member the one Plan-not-found 404', function (): void {
    [$plan] = schedulingPlan();
    $outsider = User::factory()->hasProfile()->create();

    $response = withToken(bearerFor($outsider))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch());

    expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"Plan not found."}']);
});

it('refuses a search on an archived Plan with 409', function (): void {
    [$plan, $owner] = schedulingPlan();
    $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    $response = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch());

    expect([$response->getStatusCode(), $response->getContent()])->toBe([409, '{"message":"This Plan has been archived."}']);
});

it('lets an unverified owner search - verification gates nothing', function (): void {
    [$plan, $owner] = schedulingPlan();
    $owner->forceFill(['email_verified_at' => null])->save();

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated();
});

it('validates the search request', function (Closure $payload, string $field): void {
    [$plan, $owner] = schedulingPlan();

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", $payload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'no duration' => [fn () => eveningSearch(['duration_minutes' => null]), 'duration_minutes'],
    'duration of 10' => [fn () => eveningSearch(['duration_minutes' => 10]), 'duration_minutes'],
    'duration not a multiple of 15' => [fn () => eveningSearch(['duration_minutes' => 50]), 'duration_minutes'],
    'duration over 12 hours' => [fn () => eveningSearch(['duration_minutes' => 735]), 'duration_minutes'],
    'no dates at all' => [fn () => ['duration_minutes' => 60], 'dates'],
    'dates and a range together' => [fn () => eveningSearch(['date_from' => weekAhead(), 'date_to' => weekAhead(1)]), 'dates'],
    'range ending before it starts' => [fn () => ['duration_minutes' => 60, 'date_from' => weekAhead(2), 'date_to' => weekAhead()], 'date_to'],
    'range over 31 days' => [fn () => ['duration_minutes' => 60, 'date_from' => weekAhead(), 'date_to' => weekAhead(40)], 'date_to'],
    'more than 31 dates' => [fn () => eveningSearch(['dates' => array_map(fn (int $d) => weekAhead($d), range(0, 31))]), 'dates'],
    'a date in the past' => [fn () => eveningSearch(['dates' => [now('UTC')->subDays(5)->format('Y-m-d')]]), 'dates'],
    'a date over a year ahead' => [fn () => eveningSearch(['dates' => [now('UTC')->addDays(400)->format('Y-m-d')]]), 'dates'],
    'a malformed date' => [fn () => eveningSearch(['dates' => ['next saturday']]), 'dates.0'],
    'an unknown part of day' => [fn () => eveningSearch(['time_windows' => null, 'parts_of_day' => ['brunch']]), 'parts_of_day.0'],
    'parts of day and windows together' => [fn () => eveningSearch(['parts_of_day' => ['evening']]), 'parts_of_day'],
    'a window off the quarter hour' => [fn () => eveningSearch(['time_windows' => [['start' => '17:10', 'end' => '22:00']]]), 'time_windows.0.start'],
    'a window ending before it starts' => [fn () => eveningSearch(['time_windows' => [['start' => '22:00', 'end' => '17:00']]]), 'time_windows.0.end'],
    'an unknown timezone' => [fn () => eveningSearch(['timezone' => 'Mars/Olympus']), 'timezone'],
    'limit over 20' => [fn () => eveningSearch(['limit' => 21]), 'limit'],
]);

it('replaces the Plan\'s suggestion list with every new search', function (): void {
    [$plan, $owner] = schedulingPlan();

    $first = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())->json('data.suggestions.0.id');
    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch(['duration_minutes' => 120]))->assertCreated();

    $current = withToken(bearerFor($owner))->getJson("/api/v1/plans/{$plan->id}/suggestions")->assertOk()->json('data');

    expect(array_column($current, 'id'))->not->toContain($first);

    // The superseded suggestion no longer accepts a response.
    $response = withToken(bearerFor($owner))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$first}/response", ['response' => 'available']);
    expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"That suggestion is no longer available."}']);
});

it('returns an empty suggestion list when nobody can make any slot', function (): void {
    [$plan, $owner, $admin, $planMember] = schedulingPlan();

    foreach ([$owner, $admin, $planMember] as $user) {
        syncedBusy($user, [[0, 24]]);
    }

    withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated()
        ->assertJsonPath('data.suggestions', []);
});

it('throttles one user to thirty searches an hour', function (): void {
    [$plan, $owner] = schedulingPlan();
    $token = bearerFor($owner);

    for ($i = 0; $i < 30; $i++) {
        withToken($token)->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch(['limit' => 1]))->assertCreated();
    }

    withToken($token)->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch(['limit' => 1]))->assertTooManyRequests();
});

it('counts a member who withdrew their busy data as unknown, not free', function (): void {
    [$plan, $owner, $admin, $planMember] = schedulingPlan();

    syncedBusy($owner);
    syncedBusy($admin);
    syncedBusy($planMember);

    $before = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated()
        ->json('data');
    expect([$before['members_with_data'], $before['suggestions'][0]['free_count'], $before['suggestions'][0]['unknown_count']])->toBe([3, 3, 0]);

    withToken(bearerFor($planMember))->deleteJson('/api/v1/me/busy-blocks')->assertNoContent();

    $after = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated()
        ->json('data');
    expect([$after['members_with_data'], $after['suggestions'][0]['free_count'], $after['suggestions'][0]['unknown_count'], $after['suggestions'][0]['score']])->toBe([2, 2, 1, 75]);
});

it('counts people invited but not yet joined as unknown, without reading their calendars', function (): void {
    [$plan, $owner, $admin, $planMember] = schedulingPlan();
    $invitee = User::factory()->hasProfile()->create();
    pendingInvitation($plan, $invitee);

    syncedBusy($owner);
    syncedBusy($admin);
    syncedBusy($planMember);
    // A busy invitee would drag the slot down if their blocks were read; they must not be.
    syncedBusy($invitee, [[17, 22]]);

    $search = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated()
        ->json('data');

    // Everyone asked is counted: three free members and one invitee nobody has data for yet.
    expect([$search['member_count'], $search['members_with_data']])->toBe([4, 3]);
    $first = $search['suggestions'][0];
    expect([$first['free_count'], $first['maybe_count'], $first['busy_count'], $first['unknown_count'], $first['member_count']])
        ->toBe([3, 0, 0, 1, 4]);
    // (4 + 4 + 4 + 1) / 16 = 81.
    expect($first['score'])->toBe(81);
});

it('stops counting an invitee once they decline or join', function (): void {
    [$plan, $owner] = schedulingPlan();
    $invitee = User::factory()->hasProfile()->create();
    $invitation = pendingInvitation($plan, $invitee);
    $invitation->status = MemberStatus::Left->value;
    $invitation->save();

    $search = withToken(bearerFor($owner))->postJson("/api/v1/plans/{$plan->id}/availability-searches", eveningSearch())
        ->assertCreated()
        ->json('data');

    expect($search['member_count'])->toBe(3);
    expect($search['suggestions'][0]['member_count'])->toBe(3);
});
