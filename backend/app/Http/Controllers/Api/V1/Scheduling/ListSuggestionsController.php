<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Scheduling;

use App\Application\Scheduling\ListPlanSuggestions;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Resources\Api\V1\Scheduling\AvailabilitySuggestionResource;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ListSuggestionsController
{
    use RequiresAuthenticatedUser;

    // List suggested times.
    //
    // The Plan's current suggestions (from its latest availability search), best first, each
    // with the members' response tally and the signed-in user's own response. Empty until an
    // organiser runs a search.
    #[Response(status: 404, description: 'No Plan with this id is visible to the signed-in user.', type: 'array{message: string}')]
    public function __invoke(Request $request, string $plan, ListPlanSuggestions $list): AnonymousResourceCollection
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'GET /plans/{plan}/suggestions');

        return AvailabilitySuggestionResource::collection($list->execute($user, $plan));
    }
}
