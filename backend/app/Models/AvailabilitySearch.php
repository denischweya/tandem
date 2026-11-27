<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $plan_id
 * @property string|null $created_by
 * @property int $duration_minutes
 * @property string $timezone
 * @property array{dates: list<string>, windows: list<array{start: string, end: string}>} $parameters
 * @property int $member_count
 * @property int $members_with_data
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Collection<int, AvailabilitySuggestion> $suggestions
 */
final class AvailabilitySearch extends Model
{
    use HasUuids;

    /** Nothing is mass-assignable. ['*'], not [] - see Plan's own docblock. */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['parameters' => 'array', 'duration_minutes' => 'integer', 'member_count' => 'integer', 'members_with_data' => 'integer'];
    }

    /** @return HasMany<AvailabilitySuggestion, $this> */
    public function suggestions(): HasMany
    {
        return $this->hasMany(AvailabilitySuggestion::class, 'search_id')->orderBy('rank');
    }
}
