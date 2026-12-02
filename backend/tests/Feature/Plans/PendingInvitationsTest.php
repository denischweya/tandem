<?php

declare(strict_types=1);

use App\Domain\Plans\ActivityType;
use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use App\Models\PlanActivity;
use App\Models\PlanMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/*
 * The organisers' side of POST /plans/{plan}/members: GET /plans/{plan}/invitations and
 * DELETE /plans/{plan}/invitations/{user}. Non-member 404 and member 403 are also swept by
 * the security matrices (NonMemberRefusalTest, PlanRoleMatrixTest); these cases pin the bodies
 * and the writes.
 */

it('needs authentication', function (): void {
    $id = (string) Str::uuid7();
    getJson("/api/v1/plans/{$id}/invitations")->assertUnauthorized();
    deleteJson("/api/v1/plans/{$id}/invitations/{$id}")->assertUnauthorized();
});

it('lists a Plan\'s pending invitations, newest first, with display names and no emails', function (): void {
    [$owner, $access] = signedInPerson('Organiser');
    $plan = sharedPlan($owner, personNamed('Member'));
    $first = personNamed('First');
    $second = personNamed('Second');

    pendingInvitation($plan, $first, '2026-02-01 10:00:00+00');
    pendingInvitation($plan, $second, '2026-03-01 10:00:00+00');
    // Not pending: answered, cancelled, or on another Plan.
    PlanMember::factory()->create(['plan_id' => $plan->id, 'user_id' => personNamed('Declined')->id, 'status' => MemberStatus::Left->value, 'joined_at' => null]);
    pendingInvitation(ownedPlan($owner), personNamed('Elsewhere'));

    $response = withToken($access)->getJson("/api/v1/plans/{$plan->id}/invitations")->assertOk();

    expect($response->json('data'))->toBe([
        ['user_id' => $second->id, 'display_name' => 'Second', 'avatar_url' => null, 'invited_at' => '2026-03-01T10:00:00.000+00:00'],
        ['user_id' => $first->id, 'display_name' => 'First', 'avatar_url' => null, 'invited_at' => '2026-02-01T10:00:00.000+00:00'],
    ]);
    expect($response->json('meta.next_cursor'))->toBeNull();
    expect($response->getContent())->not->toContain('@');

    $page = withToken($access)->getJson("/api/v1/plans/{$plan->id}/invitations?limit=1")->assertOk();
    expect(pluckJson($page, 'data', 'user_id'))->toBe([$second->id]);
    $next = withToken($access)->getJson("/api/v1/plans/{$plan->id}/invitations?limit=1&cursor=".$page->json('meta.next_cursor'))->assertOk();
    expect(pluckJson($next, 'data', 'user_id'))->toBe([$first->id]);
    expect($next->json('meta.next_cursor'))->toBeNull();
});

it('lets an admin list, refuses a plain member, and answers a non-member with the Plan 404', function (): void {
    [$owner] = signedInPerson('Organiser');
    [$admin, $adminAccess] = signedInPerson('Admin');
    [$member, $memberAccess] = signedInPerson('Member');
    [, $strangerAccess] = signedInPerson('Stranger');
    $plan = ownedPlan($owner);
    member($plan, $admin, MemberRole::Admin, '2026-01-02T00:00:00+00:00');
    member($plan, $member, MemberRole::Member, '2026-01-03T00:00:00+00:00');
    pendingInvitation($plan, personNamed('Invitee'));

    withToken($adminAccess)->getJson("/api/v1/plans/{$plan->id}/invitations")->assertOk()->assertJsonCount(1, 'data');
    forgetAuthenticatedUser();
    withToken($memberAccess)->getJson("/api/v1/plans/{$plan->id}/invitations")->assertForbidden();
    forgetAuthenticatedUser();
    withToken($strangerAccess)->getJson("/api/v1/plans/{$plan->id}/invitations")->assertNotFound()->assertExactJson(['message' => 'Plan not found.']);
});

it('still lists the pending invitations of an archived Plan', function (): void {
    [$owner, $access] = signedInPerson('Organiser');
    $plan = ownedPlan($owner);
    pendingInvitation($plan, personNamed('Invitee'));
    $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    withToken($access)->getJson("/api/v1/plans/{$plan->id}/invitations")->assertOk()->assertJsonCount(1, 'data');
});

it('cancels a pending invitation: the row becomes removed, with an invitation.cancelled row', function (): void {
    [$owner] = signedInPerson('Organiser');
    [$admin, $adminAccess] = signedInPerson('Admin');
    [$invitee, $inviteeAccess] = signedInPerson('Invitee');
    $plan = ownedPlan($owner);
    member($plan, $admin, MemberRole::Admin, '2026-01-02T00:00:00+00:00');
    pendingInvitation($plan, $invitee);

    // An admin may cancel an invitation the owner sent: the capability is the plan's, not the
    // sender's (plan_members records no sender).
    withToken($adminAccess)->deleteJson("/api/v1/plans/{$plan->id}/invitations/{$invitee->id}")->assertNoContent();

    $row = PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $invitee->id)->sole();
    expect($row->status)->toBe(MemberStatus::Removed->value);
    expect($row->role)->toBe(MemberRole::Member->value);

    $activity = PlanActivity::query()->where('activity_type', ActivityType::InvitationCancelled->value)->sole();
    expect($activity->plan_id)->toBe($plan->id);
    expect($activity->actor_id)->toBe($admin->id);
    expect($activity->subject_type)->toBe('User');
    expect($activity->subject_id)->toBe($invitee->id);

    // The invitee no longer has anything to answer, and nothing to see.
    forgetAuthenticatedUser();
    withToken($inviteeAccess)->getJson('/api/v1/invitations')->assertOk()->assertJsonCount(0, 'data');
    withToken($inviteeAccess)->postJson("/api/v1/invitations/{$plan->id}/accept")->assertNotFound();
    withToken($inviteeAccess)->getJson("/api/v1/plans/{$plan->id}")->assertNotFound();
});

it('lets a cancelled person be asked again', function (): void {
    [$owner, $access] = signedInPerson('Organiser');
    $friend = personNamed('Friend');
    sharedPlan($owner, $friend);
    $plan = ownedPlan($owner);
    pendingInvitation($plan, $friend);

    withToken($access)->deleteJson("/api/v1/plans/{$plan->id}/invitations/{$friend->id}")->assertNoContent();
    withToken($access)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$friend->id]])
        ->assertOk()
        ->assertJsonPath('data.invited.0.user_id', $friend->id);

    expect(PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $friend->id)->sole()->status)
        ->toBe(MemberStatus::Invited->value);
});

it('answers the one invitation 404 when there is no pending invitation to cancel', function (string $variant): void {
    [$owner, $access] = signedInPerson('Organiser');
    $plan = ownedPlan($owner);
    $person = personNamed('Person');

    $target = match ($variant) {
        'never asked' => $person->id,
        'already active' => (function () use ($plan, $person): string {
            member($plan, $person, MemberRole::Member, '2026-01-02T00:00:00+00:00');

            return $person->id;
        })(),
        'already declined' => (function () use ($plan, $person): string {
            PlanMember::factory()->create(['plan_id' => $plan->id, 'user_id' => $person->id, 'status' => MemberStatus::Left->value, 'joined_at' => null]);

            return $person->id;
        })(),
        'invited elsewhere' => (function () use ($owner, $person): string {
            pendingInvitation(ownedPlan($owner), $person);

            return $person->id;
        })(),
        'uppercase id' => (function () use ($plan, $person): string {
            pendingInvitation($plan, $person);

            return strtoupper($person->id);
        })(),
        'malformed id' => 'not-a-uuid',
        'the owner' => $owner->id,
        default => throw new RuntimeException('Unknown dataset case.'),
    };

    $before = PlanActivity::query()->count();

    withToken($access)->deleteJson("/api/v1/plans/{$plan->id}/invitations/{$target}")
        ->assertNotFound()
        ->assertExactJson(['message' => 'That invitation is no longer available.']);

    expect(PlanActivity::query()->count())->toBe($before);
})->with(['never asked', 'already active', 'already declined', 'invited elsewhere', 'uppercase id', 'malformed id', 'the owner']);

it('refuses a plain member (403) and a non-member (Plan 404) before looking at the invitation', function (): void {
    [$owner] = signedInPerson('Organiser');
    [$member, $memberAccess] = signedInPerson('Member');
    [, $strangerAccess] = signedInPerson('Stranger');
    $invitee = personNamed('Invitee');
    $plan = ownedPlan($owner);
    member($plan, $member, MemberRole::Member, '2026-01-02T00:00:00+00:00');
    pendingInvitation($plan, $invitee);

    withToken($memberAccess)->deleteJson("/api/v1/plans/{$plan->id}/invitations/{$invitee->id}")->assertForbidden();
    forgetAuthenticatedUser();
    withToken($strangerAccess)->deleteJson("/api/v1/plans/{$plan->id}/invitations/{$invitee->id}")
        ->assertNotFound()
        ->assertExactJson(['message' => 'Plan not found.']);

    expect(PlanMember::query()->where('user_id', $invitee->id)->sole()->status)->toBe(MemberStatus::Invited->value);
});

it('refuses to cancel on an archived Plan with the archived 409', function (): void {
    [$owner, $access] = signedInPerson('Organiser');
    $invitee = personNamed('Invitee');
    $plan = ownedPlan($owner);
    pendingInvitation($plan, $invitee);
    $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    withToken($access)->deleteJson("/api/v1/plans/{$plan->id}/invitations/{$invitee->id}")->assertStatus(409);

    expect(PlanMember::query()->where('user_id', $invitee->id)->sole()->status)->toBe(MemberStatus::Invited->value);
});

it('does not require a verified email for either route', function (): void {
    [$owner, $access] = signedInPerson('Organiser', verified: false);
    $invitee = personNamed('Invitee');
    $plan = ownedPlan($owner);
    pendingInvitation($plan, $invitee);

    withToken($access)->getJson("/api/v1/plans/{$plan->id}/invitations")->assertOk();
    withToken($access)->deleteJson("/api/v1/plans/{$plan->id}/invitations/{$invitee->id}")->assertNoContent();

    expect(PlanMember::query()->where('user_id', $invitee->id)->sole()->status)->toBe(MemberStatus::Removed->value);
});

it('leaves soft-deleted invitees out of the list', function (): void {
    [$owner, $access] = signedInPerson('Organiser');
    $plan = ownedPlan($owner);
    $gone = personNamed('Gone');
    pendingInvitation($plan, $gone);
    $gone->delete();

    withToken($access)->getJson("/api/v1/plans/{$plan->id}/invitations")->assertOk()->assertJsonCount(0, 'data');
    expect(User::withTrashed()->whereKey($gone->id)->exists())->toBeTrue();
});
