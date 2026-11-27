<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The window a user's busy blocks from one source are known to be complete for - written by
 * every busy-block sync, read by the availability engine to tell "free" from "never synced".
 *
 * @property string $id
 * @property string $user_id
 * @property string $source
 * @property Carbon $window_start
 * @property Carbon $window_end
 * @property Carbon $synced_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class SyncCursor extends Model
{
    use HasUuids;

    /** Nothing is mass-assignable. ['*'], not [] - see Plan's own docblock. */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['window_start' => 'datetime', 'window_end' => 'datetime', 'synced_at' => 'datetime'];
    }
}
