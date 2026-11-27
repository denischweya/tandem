<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Plans;

use App\Application\Plans\CancelPlanInvitation;
use App\Application\Plans\ListPendingInvitations;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Groups\ListPendingInvitationsRequest;
use App\Http\Resources\Api\V1\Groups\PendingInvitationResource;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class PendingInvitationController
{
    use RequiresAuthenticatedUser;

    // The organisers' side of POST /plans/{plan}/members: who has been asked and not yet
    // answered, and withdrawing a question. Under /plans/{plan} because only members call it,
    // so the non-member 404 is the right first answer. Both path parameters are raw strings for
    // ListPlanInvitesController's reason: an implicit binding would add a second 404 body.
    #[ResponseDoc(status: 403, description: 'The signed-in member may not see this Plan\'s pending invitations. It requires Owner or Admin, the same capability as adding people.', type: 'array{message: string}')]
    #[ResponseDoc(status: 404, description: 'No Plan with this id is visible to the signed-in user. The same body is returned for a Plan that does not exist and for one the user is not an active member of.', type: 'array{message: string}')]
    public function index(ListPendingInvitationsRequest $request, string $plan, ListPendingInvitations $listPendingInvitations): AnonymousResourceCollection
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'GET /plans/{plan}/invitations');

        $page = $listPendingInvitations->execute($user, $plan, $request->pageQuery());

        return PendingInvitationResource::collection($page->items)
            ->additional(['meta' => ['next_cursor' => $page->nextCursor === null ? null : (string) $page->nextCursor]]);
    }

    #[ResponseDoc(status: 403, description: 'The signed-in member may not cancel this Plan\'s invitations. It requires Owner or Admin, the same capability as adding people.', type: 'array{message: string}')]
    #[ResponseDoc(status: 404, description: 'Either no Plan with this id is visible to the signed-in user, or that person has no pending invitation to it: never asked, already answered or already cancelled. The two carry different messages.', type: 'array{message: string}')]
    #[ResponseDoc(status: 409, description: 'The Plan has been archived, so it can no longer be written to. Reading its pending invitations still works.', type: 'array{message: string}')]
    public function destroy(Request $request, string $plan, string $invitee, CancelPlanInvitation $cancelPlanInvitation): Response
    {
        $actor = $this->requireAuthenticatedUser($request->user(), 'DELETE /plans/{plan}/invitations/{invitee}');

        $cancelPlanInvitation->execute($actor, $plan, $invitee);

        return response()->noContent();
    }
}
