<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $search_id
 * @property string $plan_id
 * @property int $rank
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property int $score
 * @property int $free_count
 * @property int $maybe_count
 * @property int $busy_count
 * @property int $unknown_count
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read AvailabilitySearch $search
 */
final class AvailabilitySuggestion extends Model
{
    use HasUuids;

    /** Nothing is mass-assignable. ['*'], not [] - see Plan's own docblock. */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'rank' => 'integer',
            'score' => 'integer',
            'free_count' => 'integer',
            'maybe_count' => 'integer',
            'busy_count' => 'integer',
            'unknown_count' => 'integer',
        ];
    }

    /** @return BelongsTo<AvailabilitySearch, $this> */
    public function search(): BelongsTo
    {
        return $this->belongsTo(AvailabilitySearch::class, 'search_id');
    }
}
