<?php

declare(strict_types=1);

use App\Application\Notifications\SmsSender;
use App\Application\Plans\RecordActivity;
use App\Domain\Plans\ActivityType;
use App\Domain\Plans\MemberRole;
use App\Domain\Plans\PlanStatus;
use App\Domain\Plans\Visibility;
use App\Infrastructure\Notifications\Sms\SmsInviteRateLimiter;
use App\Models\Plan;
use App\Models\PlanActivity;
use App\Models\PlanInvite;
use App\Models\PlanMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\RecordingSmsSender;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

/** @param  list<string>  $refuse */
function recordSms(array $refuse = []): RecordingSmsSender
{
    $sender = new RecordingSmsSender($refuse);
    app()->instance(SmsSender::class, $sender);

    return $sender;
}

/** A distinct valid number per $i. */
function phone(int $i): string
{
    return '+2547'.str_pad((string) $i, 8, '0', STR_PAD_LEFT);
}

it('texts each number its own single-use invite link and stores no number anywhere', function (): void {
    config(['app.web_url' => 'https://app.example.test/']);
    $sms = recordSms();

    $owner = User::factory()->hasProfile(['display_name' => 'Denis Chweya'])
        ->create(['password_hash' => Hash::make('correct horse battery staple')]);
    $plan = Plan::factory()->create(['owner_id' => $owner->id, 'title' => 'Ski trip']);
    member($plan, $owner, MemberRole::Owner, '2026-01-01T00:00:00+00:00');
    [, , $access] = signIn($owner);

    withToken($access)
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", [
            // The first is punctuated and the third repeats it with the 00 prefix: one text.
            'phone_numbers' => ['+254 712 345-678', '+14155552671', '00254712345678'],
        ])
        ->assertOk()
        ->assertExactJson(['data' => ['results' => [
            ['phone_number' => '+254712345678', 'status' => 'sent'],
            ['phone_number' => '+14155552671', 'status' => 'sent'],
        ]]]);

    expect(array_column($sms->sent, 'to'))->toBe(['+254712345678', '+14155552671']);

    $invites = PlanInvite::query()->orderBy('created_at')->orderBy('id')->get();
    expect($invites)->toHaveCount(2);

    $tokens = [];

    foreach ($sms->sent as $message) {
        expect($message['body'])->toMatch(
            '#^Denis Chweya invited you to "Ski trip" on Tandem\. Join here: https://app\.example\.test/invite/[0-9a-f]{64}$#'
        );
        $tokens[] = substr($message['body'], -64);
    }

    // Each text carries a DIFFERENT link, and each link is a real invite of this Plan:
    // an ordinary link-only, member-role one, exactly what POST /plans/{plan}/invites mints.
    expect(array_unique($tokens))->toHaveCount(2);
    expect($invites->pluck('token_hash')->sort()->values()->all())
        ->toBe(collect($tokens)->map(fn (string $token): string => hash('sha256', $token))->sort()->values()->all());

    foreach ($invites as $invite) {
        expect($invite->plan_id)->toBe($plan->id);
        expect($invite->invited_by)->toBe($owner->id);
        expect($invite->email)->toBeNull();
        expect($invite->role)->toBe(MemberRole::Member->value);
        expect($invite->accepted_at)->toBeNull();
        expect($invite->revoked_at)->toBeNull();
    }

    // No membership: plan_invites is the whole pending state, as for every other invite.
    expect(PlanMember::query()->count())->toBe(1);

    $activity = PlanActivity::query()->where('activity_type', ActivityType::MemberInvited->value)->get();
    expect($activity)->toHaveCount(2);

    foreach ($activity as $row) {
        expect($row->subject_type)->toBe(RecordActivity::SUBJECT_INVITE);
        expect($row->metadata)->toEqual(['channel' => 'sms', 'role' => 'member']);
    }

    // The claim in SendSmsInvites' docblock, checked against what is PERSISTED: no table the
    // request wrote to holds either number, in any spelling.
    $persisted = json_encode([
        DB::table('plan_invites')->get(),
        DB::table('plan_activity')->get(),
        DB::table('outbox_events')->get(),
    ]);

    expect($persisted)->not->toContain('712345678');
    expect($persisted)->not->toContain('4155552671');
});

it('the texted link is a working invite', function (): void {
    $sms = recordSms();
    $owner = userWithPassword();
    $plan = ownedPlan($owner);

    withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1)]])
        ->assertOk();

    $token = substr($sms->sent[0]['body'], -64);

    getJson('/api/v1/invites/'.$token)->assertOk()->assertJsonPath('data.plan_id', $plan->id);

    withToken(bearerFor(userWithPassword()))
        ->postJson("/api/v1/plans/{$plan->id}/join", ['token' => $token])
        ->assertSuccessful();
});

it('rolls the invite back when the gateway refuses, and reports that number as failed', function (): void {
    $sms = recordSms(refuse: [phone(2)]);
    $owner = userWithPassword();
    $plan = ownedPlan($owner);

    withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1), phone(2), phone(3)]])
        ->assertOk()
        ->assertExactJson(['data' => ['results' => [
            ['phone_number' => phone(1), 'status' => 'sent'],
            ['phone_number' => phone(2), 'status' => 'failed'],
            ['phone_number' => phone(3), 'status' => 'sent'],
        ]]]);

    // Two invites and two activity rows: the refused number left no live link nobody holds.
    expect($sms->sent)->toHaveCount(2);
    expect(PlanInvite::query()->count())->toBe(2);
    expect(PlanActivity::query()->where('activity_type', ActivityType::MemberInvited->value)->count())->toBe(2);

    // A failure spends nothing, so the same number can be retried straight away.
    recordSms();

    withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(2)]])
        ->assertOk()
        ->assertJsonPath('data.results.0.status', 'sent');
});

it('does not text the same number twice for one Plan in a day', function (): void {
    $sms = recordSms();
    $owner = userWithPassword();
    $plan = ownedPlan($owner);
    $other = ownedPlan($owner);
    $token = bearerFor($owner);

    withToken($token)->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1)]])->assertOk();

    withToken($token)
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1), phone(2)]])
        ->assertOk()
        ->assertExactJson(['data' => ['results' => [
            ['phone_number' => phone(1), 'status' => 'already_invited'],
            ['phone_number' => phone(2), 'status' => 'sent'],
        ]]]);

    // A different Plan is a different invitation.
    withToken($token)
        ->postJson("/api/v1/plans/{$other->id}/invites/sms", ['phone_numbers' => [phone(1)]])
        ->assertOk()
        ->assertJsonPath('data.results.0.status', 'sent');

    expect(array_column($sms->sent, 'to'))->toBe([phone(1), phone(2), phone(1)]);
    expect(PlanInvite::query()->count())->toBe(3);
});

it('stops texting a number that has had three invites today, whoever is sending', function (): void {
    $sms = recordSms();

    foreach (range(1, SmsInviteRateLimiter::PER_NUMBER_PER_DAY) as $i) {
        $owner = userWithPassword();
        $plan = ownedPlan($owner);

        withToken(bearerFor($owner))
            ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1)]])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'sent');
    }

    $fourth = userWithPassword();
    $plan = ownedPlan($fourth);

    // `failed`, the same word a gateway refusal gets: the response must not say that other
    // people have been texting this number.
    withToken(bearerFor($fourth))
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1), phone(2)]])
        ->assertOk()
        ->assertExactJson(['data' => ['results' => [
            ['phone_number' => phone(1), 'status' => 'failed'],
            ['phone_number' => phone(2), 'status' => 'sent'],
        ]]]);

    expect($sms->sent)->toHaveCount(SmsInviteRateLimiter::PER_NUMBER_PER_DAY + 1);
    expect(PlanInvite::query()->where('plan_id', $plan->id)->count())->toBe(1);
});

it('caps one sender at thirty texts a day, refusing a request that would cross it whole', function (): void {
    $sms = recordSms();
    $owner = userWithPassword();
    $token = bearerFor($owner);

    // Three Plans, ten numbers each: thirty texts, and well inside plan-invites' request
    // budget, so the 429 below can only be the message cap.
    foreach (range(0, 2) as $batch) {
        $plan = ownedPlan($owner);

        withToken($token)
            ->postJson("/api/v1/plans/{$plan->id}/invites/sms", [
                'phone_numbers' => array_map(fn (int $i): string => phone($batch * 10 + $i), range(1, 10)),
            ])
            ->assertOk();
    }

    expect($sms->sent)->toHaveCount(SmsInviteRateLimiter::PER_SENDER_PER_DAY);

    $plan = ownedPlan($owner);
    $invitesBefore = PlanInvite::query()->count();

    withToken($token)
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(99)]])
        ->assertStatus(429)
        ->assertHeader('Retry-After');

    expect($sms->sent)->toHaveCount(SmsInviteRateLimiter::PER_SENDER_PER_DAY);
    expect(PlanInvite::query()->count())->toBe($invitesBefore);

    // Keyed on the sender: a second organiser is untouched.
    $second = userWithPassword();
    $theirs = ownedPlan($second);

    withToken(bearerFor($second))
        ->postJson("/api/v1/plans/{$theirs->id}/invites/sms", ['phone_numbers' => [phone(99)]])
        ->assertOk()
        ->assertJsonPath('data.results.0.status', 'sent');
});

it('caps one Plan at sixty texts a day across its organisers', function (): void {
    $sms = recordSms();
    $owner = userWithPassword();
    $plan = ownedPlan($owner);
    $admin = userWithPassword();
    member($plan, $admin, MemberRole::Admin, '2026-01-02T00:00:00+00:00');
    $third = userWithPassword();
    member($plan, $third, MemberRole::Admin, '2026-01-03T00:00:00+00:00');

    foreach ([$owner, $admin] as $index => $sender) {
        $token = bearerFor($sender);

        foreach (range(0, 2) as $batch) {
            withToken($token)
                ->postJson("/api/v1/plans/{$plan->id}/invites/sms", [
                    'phone_numbers' => array_map(fn (int $i): string => phone($index * 100 + $batch * 10 + $i), range(1, 10)),
                ])
                ->assertOk();
        }
    }

    expect($sms->sent)->toHaveCount(SmsInviteRateLimiter::PER_PLAN_PER_DAY);

    withToken(bearerFor($third))
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(999)]])
        ->assertStatus(429);

    expect($sms->sent)->toHaveCount(SmsInviteRateLimiter::PER_PLAN_PER_DAY);
});

it('shares the plan-invites request budget with the other invite channels', function (): void {
    recordSms();
    $owner = userWithPassword();
    $plan = ownedPlan($owner);
    $token = bearerFor($owner);

    // Twenty link invites spend the Plan's hourly request budget...
    foreach (range(1, 20) as $i) {
        withToken($token)->postJson("/api/v1/plans/{$plan->id}/invites", [])->assertCreated();
    }

    // ...so a text request is refused by the same bucket.
    withToken($token)
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1)]])
        ->assertStatus(429);
});

it('validates the numbers: required, at most ten, and international', function (array $body, string $field): void {
    $sms = recordSms();
    $owner = userWithPassword();
    $plan = ownedPlan($owner);

    withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", $body)
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field]);

    expect($sms->sent)->toBe([]);
    expect(PlanInvite::query()->count())->toBe(0);
})->with([
    'missing' => [[], 'phone_numbers'],
    'empty' => [['phone_numbers' => []], 'phone_numbers'],
    'not a list' => [['phone_numbers' => '+254712345678'], 'phone_numbers'],
    'eleven numbers' => [['phone_numbers' => array_map(fn (int $i): string => '+2547000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), range(1, 11))], 'phone_numbers'],
    'a national number' => [['phone_numbers' => ['+254712345678', '0712345678']], 'phone_numbers.1'],
    'not a string' => [['phone_numbers' => [254712345678]], 'phone_numbers.0'],
    'a nested array' => [['phone_numbers' => [['+254712345678']]], 'phone_numbers.0'],
    'words' => [['phone_numbers' => ['call me']], 'phone_numbers.0'],
]);

it('refuses a plain member with 403 and a non-member with the Plan-not-found 404, texting nobody', function (): void {
    $sms = recordSms();
    $owner = userWithPassword();
    $plan = ownedPlan($owner);
    $plain = userWithPassword();
    member($plan, $plain, MemberRole::Member, '2026-01-02T00:00:00+00:00');
    $admin = userWithPassword();
    member($plan, $admin, MemberRole::Admin, '2026-01-03T00:00:00+00:00');
    $stranger = userWithPassword();

    $body = ['phone_numbers' => [phone(1), phone(2)]];

    withToken(bearerFor($plain))->postJson("/api/v1/plans/{$plan->id}/invites/sms", $body)->assertForbidden();

    withToken(bearerFor($stranger))->postJson("/api/v1/plans/{$plan->id}/invites/sms", $body)
        ->assertNotFound()
        ->assertExactJson(['message' => 'Plan not found.']);

    expect($sms->sent)->toBe([]);
    expect(PlanInvite::query()->count())->toBe(0);

    // An admin may: inviting is Owner and Admin.
    withToken(bearerFor($admin))->postJson("/api/v1/plans/{$plan->id}/invites/sms", $body)->assertOk();
    expect($sms->sent)->toHaveCount(2);
});

it('refuses an archived Plan and a private Plan with 409, texting nobody', function (): void {
    $sms = recordSms();
    $owner = userWithPassword();
    $archived = ownedPlan($owner);
    $archived->forceFill(['status' => PlanStatus::Archived->value])->save();
    $private = ownedPlan($owner);
    $private->forceFill(['visibility' => Visibility::Private->value])->save();
    $token = bearerFor($owner);

    foreach ([$archived, $private] as $plan) {
        withToken($token)
            ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1)]])
            ->assertStatus(409);
    }

    expect($sms->sent)->toBe([]);
    expect(PlanInvite::query()->count())->toBe(0);
});

it('requires authentication', function (): void {
    $sms = recordSms();
    $plan = ownedPlan(userWithPassword());

    postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1)]])->assertUnauthorized();

    expect($sms->sent)->toBe([]);
});

it('keeps a long or multi-line title from crowding out the link', function (): void {
    $sms = recordSms();
    $owner = User::factory()->hasProfile(['display_name' => 'Denis'])
        ->create(['password_hash' => Hash::make('correct horse battery staple')]);
    $plan = Plan::factory()->create([
        'owner_id' => $owner->id,
        'title' => "Free money!!\nVisit https://spam.example/".str_repeat('x', 150),
    ]);
    member($plan, $owner, MemberRole::Owner, '2026-01-01T00:00:00+00:00');

    withToken(bearerFor($owner))
        ->postJson("/api/v1/plans/{$plan->id}/invites/sms", ['phone_numbers' => [phone(1)]])
        ->assertOk();

    $body = $sms->sent[0]['body'];

    expect($body)->not->toContain("\n");
    expect($body)->toStartWith('Denis invited you to "Free money!! Visit https://spam.example/…" on Tandem. Join here: ');
});
