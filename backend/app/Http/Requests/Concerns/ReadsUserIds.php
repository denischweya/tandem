<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

/**
 * The `user_ids` half of every people-and-groups write. Two methods, both called explicitly by
 * the using class, for NormalizesEmailInput's reason: a trait that declared
 * prepareForValidation() would be silently discarded by a class declaring its own.
 *
 * Lowercased before validation, because every id this API issues is lowercase and
 * PeopleRepository treats anything else as not a person - an uppercase spelling of a real id
 * should mean the same person, not a 422. Non-string elements are left alone so the `uuid` rule
 * can refuse them with a message naming the element.
 */
trait ReadsUserIds
{
    protected function normalizeUserIds(): void
    {
        $ids = $this->input('user_ids');

        if (is_array($ids)) {
            $this->merge(['user_ids' => array_map(
                fn (mixed $id): mixed => is_string($id) ? strtolower(trim($id)) : $id,
                $ids,
            )]);
        }
    }

    /**
     * Only after validation. De-duplicated, so a repeated id is one person, not a 422.
     *
     * @return list<string>
     */
    public function userIds(): array
    {
        $ids = $this->input('user_ids');

        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter($ids, 'is_string')));
    }
}
