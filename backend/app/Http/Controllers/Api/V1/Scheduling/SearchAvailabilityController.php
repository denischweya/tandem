<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Scheduling;

use App\Application\Scheduling\RunAvailabilitySearch;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Scheduling\SearchAvailabilityRequest;
use App\Http\Resources\Api\V1\Scheduling\AvailabilitySearchResource;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

final class SearchAvailabilityController
{
    use RequiresAuthenticatedUser;

    // Find times that work.
    //
    // Runs the availability engine over every active member's synced busy blocks and stores
    // the ranked result as the Plan's current suggestion list, replacing any earlier one.
    // Owner or admin only. Members with no synced data count as unknown, never as free.
    // Suggestions carry counts only - never which member is busy.
    #[Response(status: 403, description: 'Only the Plan\'s owner or an admin can search for times, or your email address is not verified.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'No Plan with this id is visible to the signed-in user.', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The Plan has been archived.', type: 'array{message: string}')]
    #[Response(status: 429, description: 'Too many availability searches from this account: 30 per hour. Carries Retry-After.', type: 'array{message: string}')]
    public function __invoke(SearchAvailabilityRequest $request, string $plan, RunAvailabilitySearch $search): JsonResponse
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /plans/{plan}/availability-searches');

        return AvailabilitySearchResource::make($search->execute($user, $plan, $request->spec()))
            ->response()
            ->setStatusCode(201);
    }
}
