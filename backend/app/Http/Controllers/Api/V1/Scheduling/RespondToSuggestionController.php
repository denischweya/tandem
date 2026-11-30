<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Scheduling;

use App\Application\Scheduling\RespondToSuggestion;
use App\Domain\Scheduling\SuggestionResponse;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Scheduling\RespondToSuggestionRequest;
use App\Http\Resources\Api\V1\Scheduling\AvailabilitySuggestionResource;
use Dedoc\Scramble\Attributes\Response;

final class RespondToSuggestionController
{
    use RequiresAuthenticatedUser;

    // Respond to a suggested time.
    //
    // Records the signed-in member's answer - available, maybe or unavailable - replacing any
    // earlier answer to the same suggestion. Only suggestions from the Plan's latest search
    // accept responses.
    #[Response(status: 403, description: 'Your role in this Plan may not answer suggested times.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'No Plan with this id is visible to the signed-in user, or the suggestion is not one of the Plan\'s current suggestions.', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The Plan has been archived.', type: 'array{message: string}')]
    public function __invoke(RespondToSuggestionRequest $request, string $plan, string $suggestion, RespondToSuggestion $respond): AvailabilitySuggestionResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'PUT /plans/{plan}/suggestions/{suggestion}/response');

        return AvailabilitySuggestionResource::make($respond->execute(
            $user,
            $plan,
            $suggestion,
            SuggestionResponse::from($request->string('response')->toString()),
        ));
    }
}
