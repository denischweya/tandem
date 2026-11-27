<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Scheduling;

use App\Application\Plans\PlanSummary;
use App\Application\Scheduling\ConfirmSuggestion;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Scheduling\ConfirmSuggestionRequest;
use App\Http\Resources\Api\V1\Plans\PlanResource;
use Dedoc\Scramble\Attributes\Response;

final class ConfirmSuggestionController
{
    use RequiresAuthenticatedUser;

    // Confirm a suggested time.
    //
    // Makes the suggestion the Plan's confirmed event and returns the Plan with its `event`.
    // If the Plan already has a confirmed event, it is rescheduled to this time instead.
    // `location` omitted keeps the current location; null clears it. Owner or admin only.
    #[Response(status: 403, description: 'Only the Plan\'s owner or an admin can confirm a time, or your email address is not verified.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'No Plan with this id is visible to the signed-in user, or the suggestion is not one of the Plan\'s current suggestions.', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The Plan has been archived.', type: 'array{message: string}')]
    public function __invoke(ConfirmSuggestionRequest $request, string $plan, string $suggestion, ConfirmSuggestion $confirm): PlanResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /plans/{plan}/suggestions/{suggestion}/confirm');

        $location = $request->input('location');

        return PlanResource::make(PlanSummary::fromContext($confirm->execute(
            $user,
            $plan,
            $suggestion,
            $request->exists('location'),
            is_string($location) ? $location : null,
        )));
    }
}
