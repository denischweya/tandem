<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Groups;

use App\Application\Groups\AddGroupMembers;
use App\Application\Groups\RemoveGroupMember;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Groups\AddGroupMembersRequest;
use App\Http\Resources\Api\V1\Groups\GroupResource;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class GroupMemberController
{
    use RequiresAuthenticatedUser;

    // 200 with the whole Group rather than 201: the Group is not a new resource, and returning
    // it saves the client a refetch of a list it is about to render.
    #[ResponseDoc(status: 404, description: 'No group with this id belongs to the signed-in user. A group owned by someone else answers exactly the same way.', type: 'array{message: string}')]
    #[ResponseDoc(status: 429, description: 'Too many group changes from this account: 60 per hour. Carries Retry-After.', type: 'array{message: string}')]
    public function store(AddGroupMembersRequest $request, string $group, AddGroupMembers $addGroupMembers): GroupResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /groups/{group}/members');

        return GroupResource::make($addGroupMembers->execute($user->id, $group, $request->userIds()));
    }

    #[ResponseDoc(status: 404, description: 'Either no group with this id belongs to the signed-in user, or the named person is not in it. The body says which.', type: 'array{message: string}')]
    public function destroy(Request $request, string $group, string $user, RemoveGroupMember $removeGroupMember): Response
    {
        $actor = $this->requireAuthenticatedUser($request->user(), 'DELETE /groups/{group}/members/{user}');

        $removeGroupMember->execute($actor->id, $group, $user);

        return response()->noContent();
    }
}
