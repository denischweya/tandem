<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Plans;

use App\Application\Plans\AddPlanMembers;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Groups\AddPlanMembersRequest;
use App\Http\Resources\Api\V1\Groups\AddedPlanMembersResource;
use Dedoc\Scramble\Attributes\Response;

final class AddPlanMembersController
{
    use RequiresAuthenticatedUser;

    // 200, not 201: nobody is a member yet - each person gets a pending invitation they accept
    // or decline (POST /invitations/{plan}/accept|decline). The whole User reaches the use case,
    // as for RemoveMember, without this file naming a model class.
    #[Response(status: 403, description: 'The signed-in user is a member of this Plan but may not add people to it (only the owner and admins can), or has not verified their email address. The body says which.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'Either no Plan with this id exists, or the signed-in user is not an active member of it. The two answers are deliberately identical.', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The Plan is archived, or it is private. Nobody can be added to either. The body says which.', type: 'array{message: string}')]
    #[Response(status: 429, description: 'Too many invitations: 50 per day from this account, or 20 per hour for this Plan, shared with invite links and email invites. Carries Retry-After.', type: 'array{message: string}')]
    public function __invoke(AddPlanMembersRequest $request, string $plan, AddPlanMembers $addPlanMembers): AddedPlanMembersResource
    {
        $actor = $this->requireAuthenticatedUser($request->user(), 'POST /plans/{plan}/members');

        return AddedPlanMembersResource::make($addPlanMembers->execute(
            $actor,
            $plan,
            $request->userIds(),
            $request->groupId(),
        ));
    }
}
