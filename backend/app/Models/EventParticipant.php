<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_id
 * @property string $user_id
 * @property string $status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class EventParticipant extends Model
{
    use HasUuids;

    /** Nothing is mass-assignable. ['*'], not [] - see Plan's own docblock. */
    protected $guarded = ['*'];
}
