<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One busy interval of one user - blueprint §153's BusyBlock, persisted. No title, location or
 * attendee column exists, deliberately: the server never learns what the user is doing.
 *
 * @property string $id
 * @property string $user_id
 * @property string $source
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property bool $tentative
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class ManualBusyBlock extends Model
{
    use HasUuids;

    /** Nothing is mass-assignable. ['*'], not [] - see Plan's own docblock. */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'tentative' => 'boolean'];
    }
}
