<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Groups;

use App\Http\Requests\Concerns\ReadsUserIds;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class AddPlanMembersRequest extends FormRequest
{
    use ReadsUserIds;

    /** The most people one request may name in user_ids; a group_id adds at most a Group's cap on top. */
    public const MAX_PER_REQUEST = 50;

    protected function prepareForValidation(): void
    {
        $this->normalizeUserIds();

        $group = $this->input('group_id');

        if (is_string($group)) {
            $this->merge(['group_id' => strtolower(trim($group))]);
        }
    }

    /**
     * `user_ids`, `group_id`, or both - and at least one, which after() enforces because a
     * `required_without` pair cannot also be `sometimes` (a `sometimes` field that is absent
     * skips every rule, the required_without included).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_ids' => ['sometimes', 'array', 'min:1', 'max:'.self::MAX_PER_REQUEST],
            'user_ids.*' => ['string', 'uuid'],
            'group_id' => ['sometimes', 'string', 'uuid'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->has('user_ids') && ! $this->has('group_id')) {
                    $validator->errors()->add('user_ids', 'Choose at least one person or a group.');
                }
            },
        ];
    }

    public function groupId(): ?string
    {
        $group = $this->input('group_id');

        return is_string($group) ? $group : null;
    }
}
