<?php

declare(strict_types=1);

use App\Models\ManualBusyBlock;
use App\Models\SyncCursor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\withToken;

uses(RefreshDatabase::class);

function busyDay(int $hour, int $minute = 0): string
{
    return Carbon::now('UTC')->addDays(7)->setTime($hour, $minute)->format('Y-m-d\TH:i:s\Z');
}

/**
 * @param  list<array<string, mixed>>  $blocks
 * @return array<string, mixed>
 */
function busyPayload(array $blocks): array
{
    return ['window_start' => busyDay(0), 'window_end' => Carbon::now('UTC')->addDays(14)->startOfDay()->format(DATE_ATOM), 'blocks' => $blocks];
}

it('refuses an unauthenticated caller', function (): void {
    getJson('/api/v1/me/busy-blocks')->assertUnauthorized();
    putJson('/api/v1/me/busy-blocks', busyPayload([]))->assertUnauthorized();
});

it('answers an empty schedule with null window fields before the first sync', function (): void {
    $user = User::factory()->hasProfile()->create();

    withToken($user->createToken('t')->plainTextToken)->getJson('/api/v1/me/busy-blocks')
        ->assertOk()
        ->assertExactJson(['data' => ['source' => 'device', 'window_start' => null, 'window_end' => null, 'synced_at' => null, 'blocks' => []]]);
});

it('stores uploaded busy intervals and the synced window, and reads them back', function (): void {
    $user = User::factory()->hasProfile()->create();
    $token = $user->createToken('t')->plainTextToken;

    $response = withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([
        ['start' => busyDay(18), 'end' => busyDay(20)],
        ['start' => busyDay(9), 'end' => busyDay(10), 'tentative' => true],
    ]))->assertOk();

    $response->assertJsonPath('data.source', 'device');
    $response->assertJsonCount(2, 'data.blocks');
    // Earliest first, with nothing but the interval and its hardness.
    expect(array_keys($response->json('data.blocks.0')))->toBe(['id', 'source', 'start', 'end', 'tentative']);
    $response->assertJsonPath('data.blocks.0.tentative', true);
    $response->assertJsonPath('data.blocks.1.start', Carbon::parse(busyDay(18))->format(DATE_RFC3339_EXTENDED));

    expect(SyncCursor::query()->where('user_id', $user->id)->count())->toBe(1);

    withToken($token)->getJson('/api/v1/me/busy-blocks')->assertOk()->assertJsonCount(2, 'data.blocks');
});

it('replaces only the blocks that overlap the new window, and clips uploads to it', function (): void {
    $user = User::factory()->hasProfile()->create();
    $token = $user->createToken('t')->plainTextToken;

    withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([
        ['start' => busyDay(8), 'end' => busyDay(9)],
        ['start' => busyDay(18), 'end' => busyDay(20)],
    ]))->assertOk();

    // A second sync covering only the evening: the morning block survives, the evening one is
    // replaced, and a block running past the window's end is clipped to it.
    withToken($token)->putJson('/api/v1/me/busy-blocks', [
        'window_start' => busyDay(17),
        'window_end' => busyDay(22),
        'blocks' => [['start' => busyDay(21), 'end' => busyDay(23, 30)]],
    ])->assertOk()
        ->assertJsonCount(2, 'data.blocks')
        ->assertJsonPath('data.blocks.0.start', Carbon::parse(busyDay(8))->format(DATE_RFC3339_EXTENDED))
        ->assertJsonPath('data.blocks.1.end', Carbon::parse(busyDay(22))->format(DATE_RFC3339_EXTENDED))
        ->assertJsonPath('data.window_start', Carbon::parse(busyDay(17))->format(DATE_RFC3339_EXTENDED));
});

it('honours the offset on a window given in local time, for the stored window and the replacement', function (): void {
    $user = User::factory()->hasProfile()->create();
    $token = $user->createToken('t')->plainTextToken;
    $day = Carbon::now('UTC')->addDays(7)->format('Y-m-d');

    // 08:00-09:00 UTC lies inside a 10:00-20:00 +03:00 window (07:00-17:00 UTC), but outside
    // the 10:00-20:00 UTC window the offset-dropping bug read it as.
    ManualBusyBlock::query()->forceCreate([
        'id' => (string) Str::uuid7(),
        'user_id' => $user->id,
        'source' => 'device',
        'starts_at' => Carbon::parse($day.'T08:00:00Z'),
        'ends_at' => Carbon::parse($day.'T09:00:00Z'),
        'tentative' => false,
    ]);

    $response = withToken($token)->putJson('/api/v1/me/busy-blocks', [
        'window_start' => $day.'T10:00:00+03:00',
        'window_end' => $day.'T20:00:00+03:00',
        'blocks' => [],
    ])->assertOk();

    // 10:00+03:00 is 07:00 UTC, not 10:00 UTC.
    $response->assertJsonPath('data.window_start', Carbon::parse($day.'T07:00:00Z')->format(DATE_RFC3339_EXTENDED));
    $response->assertJsonPath('data.window_end', Carbon::parse($day.'T17:00:00Z')->format(DATE_RFC3339_EXTENDED));

    $cursor = SyncCursor::query()->where('user_id', $user->id)->sole();
    expect($cursor->window_start->getTimestamp())->toBe(Carbon::parse($day.'T07:00:00Z')->getTimestamp());

    // The 08:00 UTC block sat inside the real window, so the empty upload replaced it.
    expect(ManualBusyBlock::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('accepts an empty upload as "free for the whole window"', function (): void {
    $user = User::factory()->hasProfile()->create();
    $token = $user->createToken('t')->plainTextToken;

    withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([['start' => busyDay(18), 'end' => busyDay(20)]]))->assertOk();
    withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([]))->assertOk()->assertJsonCount(0, 'data.blocks');

    expect(ManualBusyBlock::query()->count())->toBe(0);
});

it('never shows one user another user\'s blocks', function (): void {
    $alice = User::factory()->hasProfile()->create();
    $bob = User::factory()->hasProfile()->create();

    withToken($alice->createToken('t')->plainTextToken)->putJson('/api/v1/me/busy-blocks', busyPayload([['start' => busyDay(18), 'end' => busyDay(20)]]))->assertOk();

    forgetAuthenticatedUser();

    withToken($bob->createToken('t')->plainTextToken)->getJson('/api/v1/me/busy-blocks')
        ->assertOk()
        ->assertJsonCount(0, 'data.blocks')
        ->assertJsonPath('data.window_start', null);
});

it('validates the upload', function (array $payload, string $field): void {
    $user = User::factory()->hasProfile()->create();

    withToken($user->createToken('t')->plainTextToken)->putJson('/api/v1/me/busy-blocks', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'no window' => [['blocks' => []], 'window_start'],
    'no blocks key' => [fn () => ['window_start' => busyDay(0), 'window_end' => busyDay(23)], 'blocks'],
    'naive local time' => [fn () => ['window_start' => '2026-12-05T00:00:00', 'window_end' => busyDay(23), 'blocks' => []], 'window_start'],
    'window ending before it starts' => [fn () => ['window_start' => busyDay(23), 'window_end' => busyDay(1), 'blocks' => []], 'window_end'],
    'window over 180 days' => [fn () => ['window_start' => busyDay(0), 'window_end' => Carbon::now('UTC')->addDays(200)->format(DATE_ATOM), 'blocks' => []], 'window_end'],
    'block ending before it starts' => [fn () => busyPayload([['start' => busyDay(20), 'end' => busyDay(18)]]), 'blocks.0.end'],
    'block missing its end' => [fn () => busyPayload([['start' => busyDay(20)]]), 'blocks.0.end'],
    'non-boolean tentative' => [fn () => busyPayload([['start' => busyDay(18), 'end' => busyDay(20), 'tentative' => 'perhaps']]), 'blocks.0.tentative'],
    'more than 1000 blocks' => [fn () => busyPayload(array_fill(0, 1001, ['start' => busyDay(18), 'end' => busyDay(20)])), 'blocks'],
]);

it('throttles a user to sixty syncs an hour', function (): void {
    $user = User::factory()->hasProfile()->create();
    $token = $user->createToken('t')->plainTextToken;

    for ($i = 0; $i < 60; $i++) {
        withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([]))->assertOk();
    }

    withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([]))->assertTooManyRequests();
    // The read is not throttled.
    withToken($token)->getJson('/api/v1/me/busy-blocks')->assertOk();
});

it('deletes a user\'s busy data immediately when they delete their account', function (): void {
    $user = userWithPassword();
    [, , $access] = signIn($user);

    withToken($access)->putJson('/api/v1/me/busy-blocks', busyPayload([['start' => busyDay(18), 'end' => busyDay(20)]]))->assertOk();

    withToken($access)->deleteJson('/api/v1/me', ['password' => 'correct horse battery staple'])->assertNoContent();

    expect(ManualBusyBlock::query()->where('user_id', $user->id)->count())->toBe(0);
    expect(SyncCursor::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('withdraws every device block and the synced window, reverting the caller to "never synced"', function (): void {
    $user = User::factory()->hasProfile()->create();
    $other = User::factory()->hasProfile()->create();
    $token = $user->createToken('t')->plainTextToken;

    withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([['start' => busyDay(18), 'end' => busyDay(20)]]))->assertOk();
    forgetAuthenticatedUser();
    withToken($other->createToken('t')->plainTextToken)->putJson('/api/v1/me/busy-blocks', busyPayload([['start' => busyDay(18), 'end' => busyDay(20)]]))->assertOk();
    forgetAuthenticatedUser();

    withToken($token)->deleteJson('/api/v1/me/busy-blocks')->assertNoContent();

    expect(ManualBusyBlock::query()->where('user_id', $user->id)->count())->toBe(0);
    expect(SyncCursor::query()->where('user_id', $user->id)->count())->toBe(0);
    // Another user's data is untouched.
    expect(ManualBusyBlock::query()->where('user_id', $other->id)->count())->toBe(1);
    expect(SyncCursor::query()->where('user_id', $other->id)->count())->toBe(1);

    withToken($token)->getJson('/api/v1/me/busy-blocks')
        ->assertExactJson(['data' => ['source' => 'device', 'window_start' => null, 'window_end' => null, 'synced_at' => null, 'blocks' => []]]);
});

it('withdraws idempotently, including before any sync', function (): void {
    $user = User::factory()->hasProfile()->create();
    $token = $user->createToken('t')->plainTextToken;

    withToken($token)->deleteJson('/api/v1/me/busy-blocks')->assertNoContent();
    withToken($token)->deleteJson('/api/v1/me/busy-blocks')->assertNoContent();
});

it('refuses an unauthenticated withdrawal', function (): void {
    deleteJson('/api/v1/me/busy-blocks')->assertUnauthorized();
});

it('charges a withdrawal to the same hourly budget as a sync', function (): void {
    $user = User::factory()->hasProfile()->create();
    $token = $user->createToken('t')->plainTextToken;

    for ($i = 0; $i < 59; $i++) {
        withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([]))->assertOk();
    }

    withToken($token)->deleteJson('/api/v1/me/busy-blocks')->assertNoContent();
    withToken($token)->deleteJson('/api/v1/me/busy-blocks')->assertTooManyRequests();
    withToken($token)->putJson('/api/v1/me/busy-blocks', busyPayload([]))->assertTooManyRequests();
});
