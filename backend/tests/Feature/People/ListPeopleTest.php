<?php

declare(strict_types=1);

use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use App\Models\Plan;
use App\Models\PlanMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\getJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/** Sets a Plan's created_at, which is what last_planned_at reads. */
function plannedAt(Plan $plan, string $instant): Plan
{
    DB::table('plans')->where('id', $plan->id)->update(['created_at' => $instant]);

    return $plan;
}

it('requires authentication', function (): void {
    getJson('/api/v1/people')->assertUnauthorized();
});

it('lists everyone the viewer shares an active Plan with, once each, with the count and the latest Plan', function (): void {
    [$viewer, $access] = signedInPerson('Viewer');
    $amina = personNamed('Amina');
    $brian = personNamed('Brian');
    $stranger = personNamed('Stranger');

    plannedAt(sharedPlan($viewer, $amina, $brian), '2026-03-01 10:00:00+00');
    plannedAt(sharedPlan($amina, $viewer), '2026-05-01 10:00:00+00');
    // A Plan the viewer is not in: Stranger shares nothing with the viewer.
    sharedPlan($stranger, $amina);

    $response = withToken($access)->getJson('/api/v1/people')->assertOk();

    expect($response->json('data'))->toBe([
        [
            'user_id' => $amina->id,
            'display_name' => 'Amina',
            'avatar_url' => null,
            'shared_plan_count' => 2,
            'last_planned_at' => '2026-05-01T10:00:00.000+00:00',
        ],
        [
            'user_id' => $brian->id,
            'display_name' => 'Brian',
            'avatar_url' => null,
            'shared_plan_count' => 1,
            'last_planned_at' => '2026-03-01T10:00:00.000+00:00',
        ],
    ]);
    expect($response->json('meta.next_cursor'))->toBeNull();
});

it('publishes no email and nothing but the four fields', function (): void {
    [$viewer, $access] = signedInPerson('Viewer');
    $amina = personNamed('Amina');
    sharedPlan($viewer, $amina);

    $row = withToken($access)->getJson('/api/v1/people')->assertOk()->json('data.0');

    expect(array_keys($row))->toBe(['user_id', 'display_name', 'avatar_url', 'shared_plan_count', 'last_planned_at']);
    expect(json_encode($row))->not->toContain($amina->email);
});

it('counts only active memberships on both sides, and archived Plans too', function (): void {
    [$viewer, $access] = signedInPerson('Viewer');
    $invitedOnly = personNamed('Invited only');
    $leftOnly = personNamed('Left only');
    $removedOnly = personNamed('Removed only');
    $archivedFriend = personNamed('Archived friend');
    $viewerLeft = personNamed('Viewer left this one');

    $plan = sharedPlan($viewer);

    foreach ([[$invitedOnly, MemberStatus::Invited], [$leftOnly, MemberStatus::Left], [$removedOnly, MemberStatus::Removed]] as [$user, $status]) {
        PlanMember::factory()->create([
            'plan_id' => $plan->id,
            'user_id' => $user->id,
            'role' => MemberRole::Member->value,
            'status' => $status->value,
            'joined_at' => $status === MemberStatus::Invited ? null : '2026-01-05T00:00:00+00:00',
        ]);
    }

    $archived = sharedPlan($viewer, $archivedFriend);
    $archived->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    // The viewer's own row is not active here, so its other members are not the viewer's People.
    $notMine = sharedPlan($viewerLeft);
    PlanMember::factory()->create([
        'plan_id' => $notMine->id,
        'user_id' => $viewer->id,
        'role' => MemberRole::Member->value,
        'status' => MemberStatus::Left->value,
        'joined_at' => '2026-01-05T00:00:00+00:00',
    ]);

    $names = collect(pluckJson(withToken($access)->getJson('/api/v1/people')->assertOk(), 'data', 'display_name'))->all();

    expect($names)->toBe(['Archived friend']);
});

it('leaves out soft-deleted and suspended accounts, and the viewer', function (): void {
    [$viewer, $access] = signedInPerson('Viewer');
    $deleted = personNamed('Deleted');
    $suspended = personNamed('Suspended');
    $kept = personNamed('Kept');

    sharedPlan($viewer, $deleted, $suspended, $kept);
    $deleted->delete();
    $suspended->forceFill(['suspended_at' => now()])->save();

    $ids = collect(pluckJson(withToken($access)->getJson('/api/v1/people')->assertOk(), 'data', 'user_id'))->all();

    expect($ids)->toBe([$kept->id]);
});

it('searches display names case-insensitively, inside the viewer\'s People only', function (): void {
    [$viewer, $access] = signedInPerson('Viewer');
    $amina = personNamed('Amina Odhiambo');
    personNamed('Amina Stranger');
    $brian = personNamed('Brian 100%');
    sharedPlan($viewer, $amina, $brian);

    $search = fn (string $q): array => collect(pluckJson(withToken($access)->getJson('/api/v1/people?q='.urlencode($q))->assertOk(), 'data', 'display_name'))->all();

    expect($search('amina'))->toBe(['Amina Odhiambo']);
    // A % or _ is a literal, not a wildcard.
    expect($search('%'))->toBe(['Brian 100%']);
    expect($search('_'))->toBe([]);
    expect($search('nobody'))->toBe([]);
});

it('pages with a keyset cursor in last-planned order, ties broken by id', function (): void {
    [$viewer, $access] = signedInPerson('Viewer');
    $people = [];

    foreach (range(1, 5) as $i) {
        $person = personNamed("Person {$i}");
        plannedAt(sharedPlan($viewer, $person), '2026-0'.$i.'-01 10:00:00+00');
        $people[] = $person;
    }

    $first = withToken($access)->getJson('/api/v1/people?limit=2')->assertOk();
    expect(collect(pluckJson($first, 'data', 'display_name'))->all())->toBe(['Person 5', 'Person 4']);

    $cursor = $first->json('meta.next_cursor');
    expect($cursor)->toBeString();

    $second = withToken($access)->getJson('/api/v1/people?limit=2&cursor='.$cursor)->assertOk();
    expect(collect(pluckJson($second, 'data', 'display_name'))->all())->toBe(['Person 3', 'Person 2']);

    $third = withToken($access)->getJson('/api/v1/people?limit=2&cursor='.$second->json('meta.next_cursor'))->assertOk();
    expect(collect(pluckJson($third, 'data', 'display_name'))->all())->toBe(['Person 1']);
    expect($third->json('meta.next_cursor'))->toBeNull();
});

it('refuses a malformed cursor, an oversized limit and an oversized search', function (): void {
    [, $access] = signedInPerson('Viewer');

    withToken($access)->getJson('/api/v1/people?cursor=not-a-cursor')->assertUnprocessable()->assertJsonValidationErrors('cursor');
    withToken($access)->getJson('/api/v1/people?limit=101')->assertUnprocessable()->assertJsonValidationErrors('limit');
    withToken($access)->getJson('/api/v1/people?q='.str_repeat('a', 81))->assertUnprocessable()->assertJsonValidationErrors('q');
});

it('answers an empty page to someone who shares no Plan', function (): void {
    [, $access] = signedInPerson('Loner');

    withToken($access)->getJson('/api/v1/people')->assertOk()->assertExactJson(['data' => [], 'meta' => ['next_cursor' => null]]);
});

it('pages through people who share the same last-planned instant without dropping or repeating anyone', function (): void {
    [$viewer, $access] = signedInPerson('Viewer');
    $people = [personNamed('Tie A'), personNamed('Tie B'), personNamed('Tie C')];
    plannedAt(sharedPlan($viewer, ...$people), '2026-04-01 10:00:00+00');

    $seen = [];
    $cursor = null;

    do {
        $response = withToken($access)->getJson('/api/v1/people?limit=1'.($cursor === null ? '' : '&cursor='.$cursor))->assertOk();
        $seen = [...$seen, ...collect(pluckJson($response, 'data', 'user_id'))->all()];
        $cursor = $response->json('meta.next_cursor');
    } while ($cursor !== null);

    $expected = collect($people)->pluck('id')->sortDesc()->values()->all();

    expect($seen)->toBe($expected);
});
