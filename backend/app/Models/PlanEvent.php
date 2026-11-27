<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A Plan's confirmed time (blueprint §11, §23). status is a plain string, read through
 * App\Domain\Scheduling\EventStatus, for the reason Plan's docblock gives for its own status.
 *
 * @property string $id
 * @property string $plan_id
 * @property string|null $created_by
 * @property string|null $suggestion_id
 * @property string $title
 * @property string|null $description
 * @property string|null $location
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string $timezone
 * @property bool $all_day
 * @property string $status
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class PlanEvent extends Model
{
    use HasUuids;

    /** Nothing is mass-assignable. ['*'], not [] - see Plan's own docblock. */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'cancelled_at' => 'datetime', 'all_day' => 'boolean'];
    }
}
