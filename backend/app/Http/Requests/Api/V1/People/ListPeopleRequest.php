<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\People;

use App\Application\Plans\PageQuery;
use App\Http\Requests\Concerns\ReadsPageQuery;
use App\Http\Rules\ValidCursor;
use Illuminate\Foundation\Http\FormRequest;

final class ListPeopleRequest extends FormRequest
{
    use ReadsPageQuery;

    /**
     * `q` is a case-insensitive substring of a display name, searched only inside the caller's
     * People (PeopleRepository::listFor()). 80 is user_profiles.display_name's column width.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** @query */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.PageQuery::MAX_LIMIT],
            /** @query */
            'cursor' => ['sometimes', 'string', new ValidCursor],
            /** @query */
            'q' => ['sometimes', 'string', 'max:80'],
        ];
    }

    public function search(): ?string
    {
        $q = trim($this->string('q')->toString());

        return $q === '' ? null : $q;
    }
}
