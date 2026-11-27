<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Scheduling;

use App\Application\Scheduling\CancelPlanEvent;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\Request;

final class CancelPlanEventController
{
    use RequiresAuthenticatedUser;

    // Cancel the confirmed time.
    //
    // Un-confirms the Plan's event: the Plan's `event` reads null again and a new suggestion
    // can be confirmed later. Succeeds when nothing is confirmed, too. Owner or admin only.
    #[Response(status: 403, description: 'Only the Plan\'s owner or an admin can cancel the confirmed time, or your email address is not verified.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'No Plan with this id is visible to the signed-in user.', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The Plan has been archived.', type: 'array{message: string}')]
    public function __invoke(Request $request, string $plan, CancelPlanEvent $cancel): \Illuminate\Http\Response
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'DELETE /plans/{plan}/event');

        $cancel->execute($user, $plan);

        return response()->noContent();
    }
}
