<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\People;

use App\Application\People\ListPeople;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\People\ListPeopleRequest;
use App\Http\Resources\Api\V1\People\PersonResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ListPeopleController
{
    use RequiresAuthenticatedUser;

    // No #[Response] attributes: the 401 comes from auth:sanctum and the 422 from the
    // FormRequest, both of which Scramble reads. There is no 403 and no 404 - the result set is
    // the authorization. The next_cursor ternary is ListPlansController's measured device for
    // keeping Scramble from publishing an unresolved template.
    public function __invoke(ListPeopleRequest $request, ListPeople $listPeople): AnonymousResourceCollection
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'GET /people');

        $page = $listPeople->execute($user->id, $request->search(), $request->pageQuery());

        return PersonResource::collection($page->items)
            ->additional(['meta' => ['next_cursor' => $page->nextCursor === null ? null : (string) $page->nextCursor]]);
    }
}
