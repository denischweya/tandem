<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Groups;

use App\Application\Plans\AcceptPlanInvitation;
use App\Application\Plans\DeclinePlanInvitation;
use App\Application\Plans\ListPlanInvitations;
use App\Application\Plans\PlanSummary;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Groups\ListPlanInvitationsRequest;
use App\Http\Resources\Api\V1\Groups\PlanInvitationResource;
use App\Http\Resources\Api\V1\Plans\PlanResource;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class PlanInvitationController
{
    use RequiresAuthenticatedUser;

    // The invitee's side of POST /plans/{plan}/members. Under /invitations rather than
    // /plans/{plan}/...: every /plans/{plan} route answers a non-member with the one
    // "Plan not found." body, and these are by definition called by someone who is not a member
    // yet - the same reason /invites/{token} sits outside /plans.
    public function index(ListPlanInvitationsRequest $request, ListPlanInvitations $listPlanInvitations): AnonymousResourceCollection
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'GET /invitations');

        $page = $listPlanInvitations->execute($user->id, $request->pageQuery());

        return PlanInvitationResource::collection($page->items)
            ->additional(['meta' => ['next_cursor' => $page->nextCursor === null ? null : (string) $page->nextCursor]]);
    }

    #[ResponseDoc(status: 404, description: 'There is no pending invitation to this Plan for the signed-in user: it was never sent, was already answered, or the Plan has been archived. The answers are deliberately identical.', type: 'array{message: string}')]
    public function accept(Request $request, string $plan, AcceptPlanInvitation $acceptPlanInvitation): PlanResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /invitations/{plan}/accept');

        return PlanResource::make(PlanSummary::fromContext($acceptPlanInvitation->execute($user->id, $plan)));
    }

    #[ResponseDoc(status: 404, description: 'There is no pending invitation to this Plan for the signed-in user: it was never sent or was already answered. The answers are deliberately identical.', type: 'array{message: string}')]
    public function decline(Request $request, string $plan, DeclinePlanInvitation $declinePlanInvitation): Response
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /invitations/{plan}/decline');

        $declinePlanInvitation->execute($user->id, $plan);

        return response()->noContent();
    }
}
