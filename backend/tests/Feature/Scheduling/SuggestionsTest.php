<?php

declare(strict_types=1);

use App\Domain\Plans\MemberStatus;
use App\Models\AvailabilityResponse;
use App\Models\PlanMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

it('lists no suggestions before any search has run', function (): void {
    [$plan, , , $planMember] = schedulingPlan();

    withToken(bearerFor($planMember))->getJson("/api/v1/plans/{$plan->id}/suggestions")
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

it('lets every member respond, tallies the answers, and shows each viewer only their own', function (): void {
    [$plan, $owner, $admin, $planMember] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($owner))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'available'])
        ->assertOk()
        ->assertJsonPath('data.id', $suggestion->id)
        ->assertJsonPath('data.viewer_response', 'available')
        ->assertJsonPath('data.responses', ['available' => 1, 'maybe' => 0, 'unavailable' => 0]);

    withToken(bearerFor($admin))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'maybe'])->assertOk();
    withToken(bearerFor($planMember))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'unavailable'])->assertOk();

    $list = withToken(bearerFor($admin))->getJson("/api/v1/plans/{$plan->id}/suggestions")->assertOk();

    $list->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.responses', ['available' => 1, 'maybe' => 1, 'unavailable' => 1])
        ->assertJsonPath('data.0.viewer_response', 'maybe');

    // Who answered what is never published - only the tally and the viewer's own answer.
    expect((string) $list->getContent())->not->toContain($owner->id);
    expect((string) $list->getContent())->not->toContain($planMember->id);
});

it('overwrites a member\'s earlier answer rather than adding a second one', function (): void {
    [$plan, $owner, , $planMember] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);
    $token = bearerFor($planMember);

    withToken($token)->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'available'])->assertOk();
    withToken($token)->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'unavailable'])
        ->assertOk()
        ->assertJsonPath('data.responses', ['available' => 0, 'maybe' => 0, 'unavailable' => 1]);

    expect(AvailabilityResponse::query()->count())->toBe(1);
});

it('stops counting the answer of a member who has left', function (): void {
    [$plan, $owner, , $planMember] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($planMember))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'available'])->assertOk();

    PlanMember::query()->where('plan_id', $plan->id)->where('user_id', $planMember->id)->update(['status' => MemberStatus::Left->value]);

    withToken(bearerFor($owner))->getJson("/api/v1/plans/{$plan->id}/suggestions")
        ->assertJsonPath('data.0.responses.available', 0);
});

it('answers a stale, foreign, unknown or malformed suggestion with the one suggestion 404', function (): void {
    [$plan, $owner] = schedulingPlan();
    $stale = suggestionFor($plan, $owner);
    suggestionFor($plan, $owner);

    [$otherPlan, $otherOwner] = schedulingPlan();
    $foreign = suggestionFor($otherPlan, $otherOwner);

    foreach ([$stale->id, $foreign->id, '019a0b7e-7c2a-7f3e-8b10-2f6c4d5e6a7b', 'not-a-uuid', strtoupper($foreign->id)] as $id) {
        $response = withToken(bearerFor($owner))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$id}/response", ['response' => 'maybe']);

        expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"That suggestion is no longer available."}'], $id);
    }
});

it('answers a non-member the one Plan-not-found 404 on the list and on a response', function (): void {
    [$plan, $owner] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);
    $outsider = User::factory()->hasProfile()->create();

    foreach ([
        ['GET', "/api/v1/plans/{$plan->id}/suggestions", []],
        ['PUT', "/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'available']],
    ] as [$method, $uri, $body]) {
        $response = withToken(bearerFor($outsider))->json($method, $uri, $body);

        expect([$response->getStatusCode(), $response->getContent()])->toBe([404, '{"message":"Plan not found."}']);
    }
});

it('keeps the list readable on an archived Plan but refuses new answers with 409', function (): void {
    [$plan, $owner, , $planMember] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);
    $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    withToken(bearerFor($planMember))->getJson("/api/v1/plans/{$plan->id}/suggestions")->assertOk()->assertJsonCount(1, 'data');

    $response = withToken(bearerFor($planMember))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'available']);
    expect([$response->getStatusCode(), $response->getContent()])->toBe([409, '{"message":"This Plan has been archived."}']);
});

it('refuses an unverified member\'s answer with 403 but lets them read', function (): void {
    [$plan, $owner, , $planMember] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);
    $planMember->forceFill(['email_verified_at' => null])->save();

    withToken(bearerFor($planMember))->getJson("/api/v1/plans/{$plan->id}/suggestions")->assertOk();
    withToken(bearerFor($planMember))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => 'available'])
        ->assertForbidden();
});

it('validates the answer', function (mixed $answer): void {
    [$plan, $owner] = schedulingPlan();
    $suggestion = suggestionFor($plan, $owner);

    withToken(bearerFor($owner))->putJson("/api/v1/plans/{$plan->id}/suggestions/{$suggestion->id}/response", ['response' => $answer])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('response');
})->with(['yes', '', null, 1]);
