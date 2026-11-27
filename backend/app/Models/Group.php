<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\GroupFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A named, reusable set of people a user plans with (ADR 0007). Private to its owner: only the
 * owner can list, read or change it, and its members are never told they are in it (see
 * backend/docs/people-groups-api.md). groups.owner_id is NOT NULL with RESTRICT, so Postgres
 * refuses to hard-delete a user who still owns a Group, which is why DeleteAccount deletes
 * every Group a departing user owns (never transfers it - that would disclose a private Group).
 *
 * @property string $id
 * @property string $owner_id
 * @property string $name
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Collection<int, GroupMember> $members
 */
final class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory, HasUuids;

    /**
     * Nothing is mass-assignable. ['*'], not [] - see the class docblock on Plan, whose whole
     * argument applies here now that the Group endpoints write these rows from validated client
     * input (the decision spec Wave 2 §12.1 item 5 deferred to this wave). Every production write
     * assigns field by field; factories are unaffected because Factory unguards.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

    /** @return HasMany<GroupMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(GroupMember::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
