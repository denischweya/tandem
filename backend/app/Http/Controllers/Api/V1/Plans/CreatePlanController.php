<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Plans;

use App\Application\Plans\CreatePlan;
use App\Application\Plans\PlanSummary;
use App\Domain\Shared\TimeZoneId;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Plans\CreatePlanRequest;
use App\Http\Resources\Api\V1\Plans\PlanResource;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

final class CreatePlanController
{
    use RequiresAuthenticatedUser;

    // The 429 is invisible to Scramble, which is why it is an attribute rather than something
    // it infers: throttle: is route middleware, and ErrorResponsesExtension does not read it.
    // type: 'array{message: string}' rather than a bare string, because that is the body -
    // without `type` the attribute publishes `type: string`, a false statement.
    #[Response(status: 429, description: 'Too many Plans created from this account: 30 per hour. Carries Retry-After.', type: 'array{message: string}')]
    public function __invoke(CreatePlanRequest $request, CreatePlan $createPlan): JsonResponse
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /plans');

        // $request->string()/->has(), not ->validated(): the INPUT bag, not the validated
        // subset. Safe here only because CreatePlanRequest::rules() leaves no reachable
        // non-scalar for either field to read: an empty 'description' becomes null through
        // the global ConvertEmptyStringsToNull before 'sometimes'+'required' 422s it, and
        // 'string' rejects an array before this line ever runs. That safety is entirely a
        // property of the rule set above, not of anything here - a later relaxation of
        // rules() (an array rule added to either field, say) would silently remove it.
        $context = $createPlan->execute(
            $user,
            $request->string('title')->toString(),
            $request->has('description') ? $request->string('description')->toString() : null,
            TimeZoneId::fromString($request->string('timezone')->toString()),
        );

        return PlanResource::make(PlanSummary::fromContext($context))->response()->setStatusCode(201);
    }
}
