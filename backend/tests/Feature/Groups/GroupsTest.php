<?php

declare(strict_types=1);

use App\Application\People\NotYourPeople;
use App\Domain\Groups\GroupLimits;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Plan;
use App\Models\PlanMember;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

it('requires authentication on every group route', function (): void {
    $id = (string) Str::uuid7();

    getJson('/api/v1/groups')->assertUnauthorized();
    postJson('/api/v1/groups', ['name' => 'X'])->assertUnauthorized();
    getJson("/api/v1/groups/{$id}")->assertUnauthorized();
});

it('creates a group from the owner\'s People and returns it with its members', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $amina = personNamed('Amina');
    $brian = personNamed('Brian');
    sharedPlan($owner, $amina, $brian);

    $response = withToken($access)->postJson('/api/v1/groups', [
        'name' => '  The Boys  ',
        // Uppercase and repeated: both are the same person.
        'user_ids' => [$amina->id, strtoupper($brian->id), $brian->id],
    ])->assertCreated();

    expect($response->json('data.name'))->toBe('The Boys');
    expect($response->json('data.member_count'))->toBe(2);
    expect(collect(pluckJson($response, 'data.members', 'display_name'))->all())->toBe(['Amina', 'Brian']);
    expect(array_keys($response->json('data')))->toBe(['id', 'name', 'member_count', 'members', 'created_at', 'updated_at']);
    expect(array_keys($response->json('data.members.0')))->toBe(['user_id', 'display_name', 'avatar_url', 'added_at']);

    $group = Group::query()->sole();
    expect($group->owner_id)->toBe($owner->id);
    expect(GroupMember::query()->where('group_id', $group->id)->count())->toBe(2);
});

it('creates an empty group, and lets an unverified account do it', function (): void {
    [, $access] = signedInPerson('Unverified', verified: false);

    withToken($access)->postJson('/api/v1/groups', ['name' => 'Family'])
        ->assertCreated()
        ->assertJsonPath('data.member_count', 0)
        ->assertJsonPath('data.members', []);
});

it('refuses anyone who is not one of the owner\'s People with one message, and writes nothing', function (string $who): void {
    [$owner, $access] = signedInPerson('Owner');
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);

    $stranger = personNamed('Stranger');
    $exFriend = personNamed('Ex friend');
    $plan = sharedPlan($owner, $exFriend);
    PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $exFriend->id)->update(['status' => 'left']);

    $target = match ($who) {
        'a stranger' => $stranger->id,
        'an unknown uuid' => (string) Str::uuid7(),
        'the owner' => $owner->id,
        'a former co-member' => $exFriend->id,
        default => throw new RuntimeException('Unknown dataset case.'),
    };

    withToken($access)->postJson('/api/v1/groups', ['name' => 'Mixed', 'user_ids' => [$friend->id, $target]])
        ->assertUnprocessable()
        ->assertJsonPath('errors.user_ids.0', NotYourPeople::MESSAGE);

    expect(Group::query()->count())->toBe(0);
    expect(GroupMember::query()->count())->toBe(0);
})->with(['a stranger', 'an unknown uuid', 'the owner', 'a former co-member']);

it('validates the name and the id list', function (array $body, string $field): void {
    [, $access] = signedInPerson('Owner');

    withToken($access)->postJson('/api/v1/groups', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'missing name' => [[], 'name'],
    'blank name' => [['name' => '   '], 'name'],
    'long name' => [['name' => str_repeat('a', GroupLimits::MAX_NAME_LENGTH + 1)], 'name'],
    'ids not a list' => [['name' => 'X', 'user_ids' => 'abc'], 'user_ids'],
    'id not a uuid' => [['name' => 'X', 'user_ids' => ['not-a-uuid']], 'user_ids.0'],
    'too many ids' => [['name' => 'X', 'user_ids' => array_map(fn () => (string) Str::uuid7(), range(1, GroupLimits::MAX_MEMBERS_PER_GROUP + 1))], 'user_ids'],
]);

it('refuses a fifty-first group with 409', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    Group::factory()->count(GroupLimits::MAX_GROUPS_PER_OWNER)->create(['owner_id' => $owner->id]);

    withToken($access)->postJson('/api/v1/groups', ['name' => 'One too many'])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'You already have the maximum number of groups. Delete one to create another.']);

    expect(Group::query()->count())->toBe(GroupLimits::MAX_GROUPS_PER_OWNER);
});

it('lists only the owner\'s groups, oldest first, with a cursor', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $other = personNamed('Other');

    foreach (['First', 'Second', 'Third'] as $i => $name) {
        Group::factory()->create(['owner_id' => $owner->id, 'name' => $name, 'created_at' => "2026-0{$i}1-01 00:00:00+00"]);
    }

    // A group someone else owns, with the viewer IN it, is still not the viewer's to see.
    $theirs = Group::factory()->create(['owner_id' => $other->id, 'name' => 'Not yours']);
    GroupMember::factory()->create(['group_id' => $theirs->id, 'user_id' => $owner->id]);

    $first = withToken($access)->getJson('/api/v1/groups?limit=2')->assertOk();
    expect(collect(pluckJson($first, 'data', 'name'))->all())->toBe(['First', 'Second']);

    $second = withToken($access)->getJson('/api/v1/groups?limit=2&cursor='.$first->json('meta.next_cursor'))->assertOk();
    expect(collect(pluckJson($second, 'data', 'name'))->all())->toBe(['Third']);
    expect($second->json('meta.next_cursor'))->toBeNull();

    withToken($access)->getJson('/api/v1/groups?limit=0')->assertUnprocessable();
});

it('shows, renames and deletes the owner\'s group', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $group = Group::factory()->create(['owner_id' => $owner->id, 'name' => 'Old']);

    withToken($access)->getJson("/api/v1/groups/{$group->id}")->assertOk()->assertJsonPath('data.name', 'Old');

    withToken($access)->patchJson("/api/v1/groups/{$group->id}", ['name' => 'New'])
        ->assertOk()
        ->assertJsonPath('data.name', 'New');

    withToken($access)->patchJson("/api/v1/groups/{$group->id}", ['name' => ''])->assertUnprocessable();

    withToken($access)->deleteJson("/api/v1/groups/{$group->id}")->assertNoContent();

    expect(Group::query()->count())->toBe(0);
});

it('leaves a Plan that came from a deleted group intact, with its association cleared', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $group = Group::factory()->create(['owner_id' => $owner->id]);
    $plan = ownedPlan($owner);
    $plan->forceFill(['group_id' => $group->id])->save();

    withToken($access)->deleteJson("/api/v1/groups/{$group->id}")->assertNoContent();

    expect(Plan::query()->find($plan->id)?->group_id)->toBeNull();
});

it('answers the one Group-not-found 404 for someone else\'s group on every route', function (string $variant): void {
    [$owner, $access] = signedInPerson('Owner');
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);

    $other = personNamed('Other');
    $theirs = Group::factory()->create(['owner_id' => $other->id, 'name' => 'Private label']);
    GroupMember::factory()->create(['group_id' => $theirs->id, 'user_id' => $friend->id]);

    $id = match ($variant) {
        'someone else\'s group' => $theirs->id,
        'an unknown uuid' => (string) Str::uuid7(),
        'a non-uuid' => 'not-a-uuid',
        'an uppercase spelling of the owner\'s own group' => strtoupper(Group::factory()->create(['owner_id' => $owner->id])->id),
        default => throw new RuntimeException('Unknown dataset case.'),
    };

    $body = '{"message":"Group not found."}';

    foreach ([
        ['GET', "/api/v1/groups/{$id}", []],
        ['PATCH', "/api/v1/groups/{$id}", ['name' => 'Hijacked']],
        ['DELETE', "/api/v1/groups/{$id}", []],
        ['POST', "/api/v1/groups/{$id}/members", ['user_ids' => [$friend->id]]],
        ['DELETE', "/api/v1/groups/{$id}/members/{$friend->id}", []],
    ] as [$method, $uri, $payload]) {
        $response = withToken($access)->json($method, $uri, $payload);

        expect([$response->getStatusCode(), $response->getContent()])->toBe([404, $body], "{$method} {$uri}");
    }

    expect(Group::query()->find($theirs->id)?->name)->toBe('Private label');
    expect(GroupMember::query()->where('group_id', $theirs->id)->count())->toBe(1);
})->with(['someone else\'s group', 'an unknown uuid', 'a non-uuid', 'an uppercase spelling of the owner\'s own group']);

it('keys groups-write on the authenticated user, sixty per hour', function (): void {
    $closure = RateLimiter::limiter('groups-write');

    if ($closure === null) {
        throw new RuntimeException("No limiter is registered under the name 'groups-write'.");
    }

    $user = personNamed('Limited');
    $request = Request::create('/api/v1/groups', 'POST');
    $request->setUserResolver(fn () => $user);

    $limit = $closure($request);

    expect($limit)->toBeInstanceOf(Limit::class);
    expect([$limit->key, $limit->maxAttempts, $limit->decaySeconds])->toBe([$user->id, 60, 3600]);
});

it('throttles group writes at sixty an hour, across both group write routes', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $group = Group::factory()->create(['owner_id' => $owner->id]);

    // Invalid bodies: each is a cheap 422, and still spends a token (route-level throttling
    // counts requests, not outcomes).
    foreach (range(1, 30) as $_) {
        withToken($access)->postJson('/api/v1/groups', [])->assertUnprocessable();
        withToken($access)->postJson("/api/v1/groups/{$group->id}/members", [])->assertUnprocessable();
    }

    withToken($access)->postJson('/api/v1/groups', ['name' => 'Sixty-first'])->assertTooManyRequests();
    withToken($access)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [(string) Str::uuid7()]])->assertTooManyRequests();

    // Reads and the shrinking writes are not limited.
    withToken($access)->getJson('/api/v1/groups')->assertOk();
    withToken($access)->patchJson("/api/v1/groups/{$group->id}", ['name' => 'Still renamable'])->assertOk();
});
