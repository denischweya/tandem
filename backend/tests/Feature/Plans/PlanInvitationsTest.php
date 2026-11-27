<?php

declare(strict_types=1);

use App\Domain\Plans\ActivityType;
use App\Domain\Plans\MemberRole;
use App\Domain\Plans\MemberStatus;
use App\Domain\Shared\Clock;
use App\Domain\Shared\FrozenClock;
use App\Models\Plan;
use App\Models\PlanActivity;
use App\Models\PlanMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Pest\Laravel\getJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/** An `invited` row, as POST /plans/{plan}/members writes it. */
function pendingInvitation(Plan $plan, User $user, string $at = '2026-02-01 10:00:00+00'): PlanMember
{
    return PlanMember::factory()->create([
        'plan_id' => $plan->id,
        'user_id' => $user->id,
        'role' => MemberRole::Member->value,
        'status' => MemberStatus::Invited->value,
        'joined_at' => null,
        'created_at' => $at,
        'updated_at' => $at,
    ]);
}

it('needs authentication', function (): void {
    getJson('/api/v1/invitations')->assertUnauthorized();
});

it('lists the viewer\'s own pending invitations on active Plans, newest first', function (): void {
    [$invitee, $access] = signedInPerson('Invitee');
    $owner = personNamed('Organiser');
    $older = sharedPlan($owner, personNamed('Someone'));
    $older->forceFill(['title' => 'Older trip'])->save();
    $newer = ownedPlan($owner);
    $newer->forceFill(['title' => 'Newer trip'])->save();
    $archived = ownedPlan($owner);
    $archived->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
    $active = ownedPlan($owner);

    pendingInvitation($older, $invitee, '2026-02-01 10:00:00+00');
    pendingInvitation($newer, $invitee, '2026-03-01 10:00:00+00');
    pendingInvitation($archived, $invitee, '2026-04-01 10:00:00+00');
    member($active, $invitee, MemberRole::Member, '2026-01-05T00:00:00+00:00');
    // Someone else's invitation is not listed.
    pendingInvitation($older, personNamed('Other invitee'));

    $response = withToken($access)->getJson('/api/v1/invitations')->assertOk();

    expect($response->json('data'))->toBe([
        [
            'plan_id' => $newer->id,
            'plan_title' => 'Newer trip',
            'owner_display_name' => 'Organiser',
            'member_count' => 1,
            'invited_at' => '2026-03-01T10:00:00.000+00:00',
        ],
        [
            'plan_id' => $older->id,
            'plan_title' => 'Older trip',
            'owner_display_name' => 'Organiser',
            'member_count' => 2,
            'invited_at' => '2026-02-01T10:00:00.000+00:00',
        ],
    ]);

    $page = withToken($access)->getJson('/api/v1/invitations?limit=1')->assertOk();
    expect($page->json('data.0.plan_id'))->toBe($newer->id);
    $next = withToken($access)->getJson('/api/v1/invitations?limit=1&cursor='.$page->json('meta.next_cursor'))->assertOk();
    expect($next->json('data.0.plan_id'))->toBe($older->id);
    expect($next->json('meta.next_cursor'))->toBeNull();
});

it('accepts an invitation: the person becomes an active member, with a member.joined row', function (): void {
    // Whole seconds: joined_at is stored at second precision (see CreatePlan's comment).
    $instant = new DateTimeImmutable('@'.time());
    app()->instance(Clock::class, new FrozenClock($instant));

    // Unverified on purpose: answering an invitation is not behind `verified`.
    [$invitee, $access] = signedInPerson('Invitee', verified: false);
    $plan = ownedPlan(personNamed('Organiser'));
    pendingInvitation($plan, $invitee);

    withToken($access)->postJson("/api/v1/invitations/{$plan->id}/accept")
        ->assertOk()
        ->assertJsonPath('data.id', $plan->id)
        ->assertJsonPath('data.viewer_role', 'member')
        ->assertJsonPath('data.member_count', 2);

    $row = PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $invitee->id)->sole();
    expect($row->status)->toBe(MemberStatus::Active->value);
    expect($row->joined_at?->getTimestamp())->toBe($instant->getTimestamp());

    $joined = PlanActivity::query()->where('plan_id', $plan->id)->where('activity_type', ActivityType::MemberJoined->value)->sole();
    expect([$joined->actor_id, $joined->subject_id])->toBe([$invitee->id, $invitee->id]);

    withToken($access)->getJson("/api/v1/plans/{$plan->id}")->assertOk();

    // A second accept finds nothing pending.
    withToken($access)->postJson("/api/v1/invitations/{$plan->id}/accept")->assertNotFound();
    expect(PlanActivity::query()->where('activity_type', ActivityType::MemberJoined->value)->count())->toBe(1);
});

it('declines an invitation: the row becomes left, with a member.declined row, and can be asked again later', function (): void {
    [$organiser, $organiserAccess] = signedInPerson('Organiser');
    [$invitee, $access] = signedInPerson('Invitee');
    sharedPlan($organiser, $invitee);
    $plan = ownedPlan($organiser);

    forgetAuthenticatedUser();
    withToken($organiserAccess)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$invitee->id]])->assertOk();

    forgetAuthenticatedUser();
    withToken($access)->postJson("/api/v1/invitations/{$plan->id}/decline")->assertNoContent();

    expect(PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $invitee->id)->value('status'))->toBe(MemberStatus::Left->value);
    $declined = PlanActivity::query()->where('plan_id', $plan->id)->where('activity_type', ActivityType::MemberDeclined->value)->sole();
    expect([$declined->actor_id, $declined->subject_id])->toBe([$invitee->id, $invitee->id]);

    withToken($access)->getJson('/api/v1/invitations')->assertOk()->assertJsonPath('data', []);
    withToken($access)->postJson("/api/v1/invitations/{$plan->id}/decline")->assertNotFound();
    withToken($access)->getJson("/api/v1/plans/{$plan->id}")->assertNotFound();

    forgetAuthenticatedUser();
    withToken($organiserAccess)->postJson("/api/v1/plans/{$plan->id}/members", ['user_ids' => [$invitee->id]])
        ->assertOk()
        ->assertJsonPath('data.invited.0.user_id', $invitee->id);
});

it('answers the one invitation 404 for every unanswerable case', function (string $variant, string $action): void {
    [$invitee, $access] = signedInPerson('Invitee');
    $owner = personNamed('Organiser');
    $plan = ownedPlan($owner);

    $planId = match ($variant) {
        'a Plan with no row for the viewer' => $plan->id,
        'an active membership' => (function () use ($plan, $invitee): string {
            member($plan, $invitee, MemberRole::Member, '2026-01-05T00:00:00+00:00');

            return $plan->id;
        })(),
        'a left row' => (function () use ($plan, $invitee): string {
            pendingInvitation($plan, $invitee)->forceFill(['status' => 'left'])->save();

            return $plan->id;
        })(),
        'someone else\'s invitation' => (function () use ($plan): string {
            pendingInvitation($plan, personNamed('Other'));

            return $plan->id;
        })(),
        'an unknown uuid' => (string) Str::uuid7(),
        'a non-uuid' => 'not-a-uuid',
        'an uppercase spelling' => (function () use ($plan, $invitee): string {
            pendingInvitation($plan, $invitee);

            return strtoupper($plan->id);
        })(),
        default => throw new RuntimeException('Unknown dataset case.'),
    };

    $response = withToken($access)->postJson("/api/v1/invitations/{$planId}/{$action}");

    expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"That invitation is no longer available."}']);
})->with([
    'a Plan with no row for the viewer',
    'an active membership',
    'a left row',
    'someone else\'s invitation',
    'an unknown uuid',
    'a non-uuid',
    'an uppercase spelling',
])->with(['accept', 'decline']);

it('refuses to accept an invitation to an archived Plan, but still lets it be declined', function (): void {
    [$invitee, $access] = signedInPerson('Invitee');
    $plan = ownedPlan(personNamed('Organiser'));
    pendingInvitation($plan, $invitee);
    $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    $response = withToken($access)->postJson("/api/v1/invitations/{$plan->id}/accept");
    expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"That invitation is no longer available."}']);
    expect(PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $invitee->id)->value('status'))->toBe('invited');

    withToken($access)->postJson("/api/v1/invitations/{$plan->id}/decline")->assertNoContent();
});

it('lets a link invite settle a pending direct invitation too', function (): void {
    [$organiser] = signedInPerson('Organiser');
    [$invitee, $access] = signedInPerson('Invitee');
    $plan = ownedPlan($organiser);
    pendingInvitation($plan, $invitee);
    [, $token] = invited($plan, $organiser, MemberRole::Member);

    forgetAuthenticatedUser();
    withToken($access)->postJson("/api/v1/plans/{$plan->id}/join", ['token' => $token])->assertOk();

    expect(PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $invitee->id)->value('status'))->toBe('active');
    expect(DB::table('plan_members')->where('plan_id', $plan->id)->where('user_id', $invitee->id)->count())->toBe(1);
    withToken($access)->getJson('/api/v1/invitations')->assertOk()->assertJsonPath('data', []);
});
