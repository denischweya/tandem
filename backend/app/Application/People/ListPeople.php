<?php

declare(strict_types=1);

namespace App\Application\People;

use App\Application\Plans\CursorPage;
use App\Application\Plans\PageQuery;

final readonly class ListPeople
{
    public function __construct(private PeopleRepository $people) {}

    /**
     * No 403 and no 404: the result set is the authorization, exactly as for GET /plans. A user
     * who shares no Plan with anyone gets an empty page.
     *
     * @return CursorPage<PersonView>
     */
    public function execute(string $viewerId, ?string $search, PageQuery $query): CursorPage
    {
        return $this->people->listFor($viewerId, $search, $query);
    }
}
