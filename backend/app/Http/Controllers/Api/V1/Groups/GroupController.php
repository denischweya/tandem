<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Groups;

use App\Application\Groups\CreateGroup;
use App\Application\Groups\DeleteGroup;
use App\Application\Groups\GetGroup;
use App\Application\Groups\ListGroups;
use App\Application\Groups\UpdateGroup;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Groups\CreateGroupRequest;
use App\Http\Requests\Api\V1\Groups\ListGroupsRequest;
use App\Http\Requests\Api\V1\Groups\UpdateGroupRequest;
use App\Http\Resources\Api\V1\Groups\GroupResource;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class GroupController
{
    use RequiresAuthenticatedUser;

    // Plain comments, not docblocks, throughout: a controller method docblock is harvested into
    // the published `summary` (see PlanMemberController). {group} is a raw string for the same
    // reason {plan} is: an implicit binding would answer a missing row with Laravel's own 404
    // body, and an owner check after binding would load another user's Group into memory.
    public function index(ListGroupsRequest $request, ListGroups $listGroups): AnonymousResourceCollection
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'GET /groups');

        $page = $listGroups->execute($user->id, $request->pageQuery());

        return GroupResource::collection($page->items)
            ->additional(['meta' => ['next_cursor' => $page->nextCursor === null ? null : (string) $page->nextCursor]]);
    }

    #[ResponseDoc(status: 409, description: 'The signed-in user already has the maximum number of groups (50).', type: 'array{message: string}')]
    #[ResponseDoc(status: 429, description: 'Too many group changes from this account: 60 per hour. Carries Retry-After.', type: 'array{message: string}')]
    public function store(CreateGroupRequest $request, CreateGroup $createGroup): JsonResponse
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /groups');

        $group = $createGroup->execute($user, trim($request->string('name')->toString()), $request->userIds());

        return GroupResource::make($group)->response()->setStatusCode(201);
    }

    #[ResponseDoc(status: 404, description: 'No group with this id belongs to the signed-in user. A group owned by someone else answers exactly the same way.', type: 'array{message: string}')]
    public function show(Request $request, string $group, GetGroup $getGroup): GroupResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'GET /groups/{group}');

        return GroupResource::make($getGroup->execute($user->id, $group));
    }

    #[ResponseDoc(status: 404, description: 'No group with this id belongs to the signed-in user. A group owned by someone else answers exactly the same way.', type: 'array{message: string}')]
    public function update(UpdateGroupRequest $request, string $group, UpdateGroup $updateGroup): GroupResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'PATCH /groups/{group}');

        return GroupResource::make($updateGroup->execute(
            $user->id,
            $group,
            trim($request->string('name')->toString()),
        ));
    }

    #[ResponseDoc(status: 404, description: 'No group with this id belongs to the signed-in user. A group owned by someone else answers exactly the same way.', type: 'array{message: string}')]
    public function destroy(Request $request, string $group, DeleteGroup $deleteGroup): Response
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'DELETE /groups/{group}');

        $deleteGroup->execute($user->id, $group);

        return response()->noContent();
    }
}
