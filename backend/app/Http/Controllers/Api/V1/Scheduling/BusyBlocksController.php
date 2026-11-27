<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Scheduling;

use App\Application\Scheduling\GetMyBusyBlocks;
use App\Application\Scheduling\SyncDeviceBusyBlocks;
use App\Application\Scheduling\WithdrawDeviceBusyBlocks;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Scheduling\SyncBusyBlocksRequest;
use App\Http\Resources\Api\V1\Scheduling\BusyScheduleResource;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\Request;

final class BusyBlocksController
{
    use RequiresAuthenticatedUser;

    // List my device busy blocks.
    //
    // The signed-in user's own busy intervals uploaded from their phone's calendars, that have
    // not yet ended, plus the window the last sync covered. Nobody else can read these.
    public function show(Request $request, GetMyBusyBlocks $getMyBusyBlocks): BusyScheduleResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'GET /me/busy-blocks');

        return BusyScheduleResource::make($getMyBusyBlocks->execute($user));
    }

    // Sync my device busy blocks.
    //
    // Replaces every device busy block of the signed-in user that overlaps
    // [window_start, window_end) with `blocks`, and records the window as synced: inside it, a
    // time with no block counts as free when scheduling; outside every synced window it counts
    // as unknown. Send busy intervals only - never titles. Blocks are clipped to the window.
    // At most 1000 blocks and a 180-day window per request.
    #[Response(status: 429, description: 'Too many busy-block syncs from this account: 60 per hour. Carries Retry-After.', type: 'array{message: string}')]
    public function update(SyncBusyBlocksRequest $request, SyncDeviceBusyBlocks $sync): BusyScheduleResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'PUT /me/busy-blocks');

        return BusyScheduleResource::make($sync->execute($user, $request->windowStart(), $request->windowEnd(), $request->blocks()));
    }

    // Withdraw my device busy blocks.
    //
    // Deletes every device busy block of the signed-in user and forgets every window synced so
    // far, so scheduling counts them as unknown - not free - until their next sync. For a user
    // who turned calendar access off or stopped sharing every calendar; an empty sync would
    // instead claim they are free. Idempotent. Shares the sync rate limit.
    #[Response(status: 429, description: 'Too many busy-block syncs from this account: 60 per hour. Carries Retry-After.', type: 'array{message: string}')]
    public function destroy(Request $request, WithdrawDeviceBusyBlocks $withdraw): \Illuminate\Http\Response
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'DELETE /me/busy-blocks');

        $withdraw->execute($user);

        return response()->noContent();
    }
}
