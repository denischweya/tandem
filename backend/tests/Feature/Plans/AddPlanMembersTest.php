<?php

declare(strict_types=1);

use App\Application\People\NotYourPeople;
use App\Domain\Plans\ActivityType;
use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Plan;
use App\Models\PlanActivity;
use App\Models\PlanMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

use function Pest\Laravel\postJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/** A membership row's status, or null when there is none. */
function membershipStatus(Plan $plan, User $user): ?string
{
    $status = PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $user->id)->value('status');

    return is_string($status) ? $status : null;
}

it('puts the owner\'s People into the invited state, with a member.added row each, and grants them nothing yet', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    [$amina, $aminaAccess] = signedInPerson('Amina');
    $brian = personNamed('Brian');
    // Owner shares an older Plan with both, which is what makes them the owner's People.
    sharedPlan($owner, $amina, $brian);
    $plan = ownedPlan($owner);

    forgetAuthenticatedUser();

    $response = withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$amina->id, $brian->id]])
        ->assertOk();

    expect($response->json('data'))->toBe([
        'invited' => [
            ['user_id' => $amina->id, 'display_name' => 'Amina'],
            ['user_id' => $brian->id, 'display_name' => 'Brian'],
        ],
        'unchanged_user_ids' => [],
    ]);

    $row = PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $amina->id)->sole();
    expect([$row->status, $row->role, $row->joined_at])->toBe([MemberStatus::Invited->value, MemberRole::Member->value, null]);

    $activity = PlanActivity::query()->where('plan_id', $plan->id)->where('activity_type', ActivityType::MemberAdded->value)->orderBy('subject_id')->get();
    expect($activity)->toHaveCount(2);
    expect($activity->pluck('actor_id')->unique()->all())->toBe([$owner->id]);
    expect($activity->pluck('subject_type')->unique()->all())->toBe(['User']);
    expect($activity->pluck('metadata')->all())->toBe([[], []]);

    // member_count is still only the owner, and the member list does not show pending people.
    withToken($access)->getJson("/api/v1/plans/{$plan->id}")->assertOk()->assertJsonPath('data.member_count', 1);
    expect(collect(pluckJson(withToken($access)->getJson("/api/v1/plans/{$plan->id}/members"), 'data', 'user_id'))->all())->toBe([$owner->id]);

    // And the invitee cannot see the Plan until they accept.
    forgetAuthenticatedUser();
    withToken($aminaAccess)->getJson("/api/v1/plans/{$plan->id}")->assertNotFound();
    expect(collect(pluckJson(withToken($aminaAccess)->getJson('/api/v1/plans')->assertOk(), 'data', 'id'))->all())
        ->not->toContain($plan->id);
});

it('lets an admin add people too', function (): void {
    [$owner] = signedInPerson('Owner');
    [$admin, $adminAccess] = signedInPerson('Admin');
    $friend = personNamed('Friend');
    sharedPlan($admin, $friend);
    $plan = ownedPlan($owner);
    member($plan, $admin, MemberRole::Admin, '2026-01-02T00:00:00+00:00');

    forgetAuthenticatedUser();

    withToken($adminAccess)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])
        ->assertOk()
        ->assertJsonPath('data.invited.0.user_id', $friend->id);
});

it('refuses a plain member with 403', function (): void {
    [$owner] = signedInPerson('Owner');
    [$member, $memberAccess] = signedInPerson('Member');
    $friend = personNamed('Friend');
    sharedPlan($member, $friend);
    $plan = sharedPlan($owner, $member);

    forgetAuthenticatedUser();

    withToken($memberAccess)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])
        ->assertForbidden();

    expect(membershipStatus($plan, $friend))->toBeNull();
});

it('refuses an unverified owner with 403 and writes nothing', function (): void {
    [$owner, $access] = signedInPerson('Owner', verified: false);
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);
    $plan = ownedPlan($owner);

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])
        ->assertForbidden()
        ->assertJsonPath('message', 'Your email address is not verified.');

    expect(membershipStatus($plan, $friend))->toBeNull();
});

it('answers a non-member with the one Plan-not-found 404', function (string $variant): void {
    [$outsider, $access] = signedInPerson('Outsider');
    $friend = personNamed('Friend');
    sharedPlan($outsider, $friend);
    $plan = ownedPlan(personNamed('Owner'));

    $planId = match ($variant) {
        'someone else\'s Plan' => $plan->id,
        'an unknown uuid' => (string) Str::uuid7(),
        'a non-uuid' => 'not-a-uuid',
        default => throw new RuntimeException('Unknown dataset case.'),
    };

    $response = withToken($access)->postJson("/api/v1/plans/{$planId}/members", ['user_ids' => [$friend->id]]);

    expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"Plan not found."}']);
    expect(membershipStatus($plan, $friend))->toBeNull();
})->with(['someone else\'s Plan', 'an unknown uuid', 'a non-uuid']);

it('refuses an archived Plan with 409', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);
    $plan = ownedPlan($owner);
    $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This Plan has been archived.']);
});

it('refuses a private Plan with 409', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);
    $plan = ownedPlan($owner);
    $plan->forceFill(['visibility' => 'private'])->save();

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This Plan is private, so nobody else can be invited to it.']);
});

it('refuses anyone outside the actor\'s People with one message, and adds nobody from the request', function (string $who): void {
    [$owner, $access] = signedInPerson('Owner');
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);
    $plan = ownedPlan($owner);

    $target = match ($who) {
        'a stranger' => personNamed('Stranger')->id,
        'an unknown uuid' => (string) Str::uuid7(),
        'the actor' => $owner->id,
        default => throw new RuntimeException('Unknown dataset case.'),
    };

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id, $target]])
        ->assertUnprocessable()
        ->assertJsonPath('errors.user_ids.0', NotYourPeople::MESSAGE);

    expect(membershipStatus($plan, $friend))->toBeNull();
    expect(PlanActivity::query()->where('activity_type', ActivityType::MemberAdded->value)->count())->toBe(0);
})->with(['a stranger', 'an unknown uuid', 'the actor']);

it('validates the body', function (array $body, string $field): void {
    [$owner, $access] = signedInPerson('Owner');
    $plan = ownedPlan($owner);

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'neither field' => [[], 'user_ids'],
    'empty list' => [['user_ids' => []], 'user_ids'],
    'not a uuid' => [['user_ids' => ['nope']], 'user_ids.0'],
    'too many' => [['user_ids' => array_map(fn () => (string) Str::uuid7(), range(1, 51))], 'user_ids'],
    'group not a uuid' => [['group_id' => 'nope'], 'group_id'],
]);

it('adds a group\'s members, skipping anyone who is no longer one of the owner\'s People', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $amina = personNamed('Amina');
    $brian = personNamed('Brian');
    $gone = personNamed('Gone');
    $old = sharedPlan($owner, $amina, $brian, $gone);
    PlanMember::query()->where('plan_id', $old->id)->where('user_id', $gone->id)->update(['status' => 'left']);

    $group = Group::factory()->create(['owner_id' => $owner->id]);
    foreach ([$amina, $brian, $gone] as $person) {
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $person->id]);
    }

    $plan = ownedPlan($owner);

    $response = withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['group_id' => $group->id, 'user_ids' => [$amina->id]])
        ->assertOk();

    expect(collect(pluckJson($response, 'data.invited', 'user_id'))->sort()->values()->all())
        ->toBe(collect([$amina->id, $brian->id])->sort()->values()->all());
    expect($response->json('data.unchanged_user_ids'))->toBe([$gone->id]);
    expect(membershipStatus($plan, $gone))->toBeNull();
});

it('refuses a group the actor does not own as a 422 on group_id', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $plan = ownedPlan($owner);
    $theirs = Group::factory()->create(['owner_id' => personNamed('Other')->id]);

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['group_id' => $theirs->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.group_id.0', 'That group does not exist.');

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['group_id' => (string) Str::uuid7()])
        ->assertUnprocessable()
        ->assertJsonPath('errors.group_id.0', 'That group does not exist.');
});

it('reports active and already-invited people as unchanged and writes nothing for them', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $active = personNamed('Active');
    $pending = personNamed('Pending');
    sharedPlan($owner, $active, $pending);
    $plan = sharedPlan($owner, $active);

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$pending->id]])->assertOk();

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$active->id, $pending->id]])
        ->assertOk()
        ->assertJsonPath('data.invited', [])
        ->assertJsonPath('data.unchanged_user_ids', [$active->id, $pending->id]);

    expect(PlanActivity::query()->where('plan_id', $plan->id)->where('activity_type', ActivityType::MemberAdded->value)->count())->toBe(1);
    expect(membershipStatus($plan, $active))->toBe('active');
});

it('reuses a left or removed row rather than inserting a second one', function (string $previous): void {
    [$owner, $access] = signedInPerson('Owner');
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);
    $plan = ownedPlan($owner);
    $row = PlanMember::factory()->create([
        'plan_id' => $plan->id,
        'user_id' => $friend->id,
        'role' => MemberRole::Member->value,
        'status' => $previous,
        'joined_at' => '2026-01-03T00:00:00+00:00',
    ]);

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])->assertOk();

    $after = PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $friend->id)->sole();
    expect([$after->id, $after->status, $after->joined_at])->toBe([$row->id, MemberStatus::Invited->value, null]);
})->with(['left', 'removed']);

it('shares the plan-invites budget and answers 429 past it', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);
    $plan = ownedPlan($owner);

    // Twenty an hour per Plan, counted across the link/email channel and this one.
    foreach (range(1, 10) as $_) {
        withToken($access)->postJson("/api/v1/plans/{$plan->id}/invites", ['role' => 'member'])->assertCreated();
        withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])->assertOk();
    }

    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])->assertTooManyRequests();
});

it('needs authentication', function (): void {
    postJson('/api/v1/plans/'.Str::uuid7().'/members', ['user_ids' => []])->assertUnauthorized();
});
