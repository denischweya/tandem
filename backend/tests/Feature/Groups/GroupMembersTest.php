<?php

declare(strict_types=1);

use App\Application\Groups\MembershipWriter;
use App\Application\People\NotYourPeople;
use App\Domain\Groups\GroupLimits;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\PlanMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

it('adds the owner\'s People to a group, idempotently', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $amina = personNamed('Amina');
    $brian = personNamed('Brian');
    sharedPlan($owner, $amina, $brian);
    $group = Group::factory()->create(['owner_id' => $owner->id]);

    withToken($access)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$amina->id]])
        ->assertOk()
        ->assertJsonPath('data.member_count', 1);

    withToken($access)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$amina->id, $brian->id]])
        ->assertOk()
        ->assertJsonPath('data.member_count', 2);

    expect(GroupMember::query()->where('group_id', $group->id)->count())->toBe(2);
});

it('refuses a stranger with NotYourPeople\'s one message and adds nobody from the same request', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $friend = personNamed('Friend');
    $stranger = personNamed('Stranger');
    sharedPlan($owner, $friend);
    $group = Group::factory()->create(['owner_id' => $owner->id]);

    withToken($access)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$friend->id, $stranger->id]])
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => NotYourPeople::MESSAGE,
            'errors' => ['user_ids' => [NotYourPeople::MESSAGE]],
        ]);

    expect(GroupMember::query()->count())->toBe(0);
});

it('refuses to pass the group size cap, counting only the people not already in it', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $people = User::factory()->hasProfile()->count(GroupLimits::MAX_MEMBERS_PER_GROUP + 1)->create();
    sharedPlan($owner, ...$people->all());
    $group = Group::factory()->create(['owner_id' => $owner->id]);

    $list = $people->all();

    foreach (array_slice($list, 0, GroupLimits::MAX_MEMBERS_PER_GROUP - 1) as $person) {
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $person->id]);
    }

    $first = $list[0];
    $last = $list[GroupLimits::MAX_MEMBERS_PER_GROUP - 1];
    $overflow = $list[GroupLimits::MAX_MEMBERS_PER_GROUP];

    // One already in, one new: fits exactly.
    withToken($access)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$first->id, $last->id]])
        ->assertOk()
        ->assertJsonPath('data.member_count', GroupLimits::MAX_MEMBERS_PER_GROUP);

    withToken($access)->postJson("/api/v1/groups/{$group->id}/members", ['user_ids' => [$overflow->id]])
        ->assertUnprocessable()
        ->assertJsonPath('errors.user_ids.0', MembershipWriter::SIZE_MESSAGE);

    expect(GroupMember::query()->where('group_id', $group->id)->count())->toBe(GroupLimits::MAX_MEMBERS_PER_GROUP);
});

it('validates the id list', function (array $body, string $field): void {
    [$owner, $access] = signedInPerson('Owner');
    $group = Group::factory()->create(['owner_id' => $owner->id]);

    withToken($access)->postJson("/api/v1/groups/{$group->id}/members", $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing' => [[], 'user_ids'],
    'empty' => [['user_ids' => []], 'user_ids'],
    'not a uuid' => [['user_ids' => ['nope']], 'user_ids.0'],
    'not a string' => [['user_ids' => [42]], 'user_ids.0'],
]);

it('removes one person from the group and nothing else', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $amina = personNamed('Amina');
    $brian = personNamed('Brian');
    $plan = sharedPlan($owner, $amina, $brian);
    $group = Group::factory()->create(['owner_id' => $owner->id]);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $amina->id]);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $brian->id]);

    withToken($access)->deleteJson("/api/v1/groups/{$group->id}/members/{$amina->id}")->assertNoContent();

    expect(GroupMember::query()->where('group_id', $group->id)->pluck('user_id')->all())->toBe([$brian->id]);
    // Their Plan membership is untouched.
    expect(PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $amina->id)->value('status'))->toBe('active');
});

it('answers 404 for a person who is not in the group', function (string $variant): void {
    [$owner, $access] = signedInPerson('Owner');
    $group = Group::factory()->create(['owner_id' => $owner->id]);

    $user = match ($variant) {
        'a real user not in it' => personNamed('Outside')->id,
        'a non-uuid' => 'not-a-uuid',
        default => throw new RuntimeException('Unknown dataset case.'),
    };

    $response = withToken($access)->deleteJson("/api/v1/groups/{$group->id}/members/{$user}");

    expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"That person is not in this group."}']);
})->with(['a real user not in it', 'a non-uuid']);

it('hides members whose account has been deleted or suspended', function (): void {
    [$owner, $access] = signedInPerson('Owner');
    $kept = personNamed('Kept');
    $deleted = personNamed('Deleted');
    $suspended = personNamed('Suspended');
    $group = Group::factory()->create(['owner_id' => $owner->id]);

    foreach ([$kept, $deleted, $suspended] as $person) {
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $person->id]);
    }

    $deleted->delete();
    $suspended->forceFill(['suspended_at' => now()])->save();

    withToken($access)->getJson("/api/v1/groups/{$group->id}")
        ->assertOk()
        ->assertJsonPath('data.member_count', 1)
        ->assertJsonPath('data.members.0.user_id', $kept->id);
});

it('never tells a group member that the group exists', function (): void {
    [$owner] = signedInPerson('Owner');
    [$member, $memberAccess] = signedInPerson('Member');
    sharedPlan($owner, $member);
    $group = Group::factory()->create(['owner_id' => $owner->id, 'name' => 'Annoying coworkers']);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $member->id]);

    forgetAuthenticatedUser();

    $list = withToken($memberAccess)->getJson('/api/v1/groups')->assertOk();
    expect($list->json('data'))->toBe([]);
    expect($list->getContent())->not->toContain('Annoying coworkers');

    withToken($memberAccess)->getJson("/api/v1/groups/{$group->id}")->assertNotFound();
    withToken($memberAccess)->deleteJson("/api/v1/groups/{$group->id}/members/{$member->id}")->assertNotFound();

    expect(GroupMember::query()->where('group_id', $group->id)->count())->toBe(1);
});
