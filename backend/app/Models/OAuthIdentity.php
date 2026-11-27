<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\OAuthIdentityFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A provider account (Google or Apple) that can sign in as a user.
 *
 * @property string $id
 * @property string $user_id
 * @property string $provider
 * @property string $subject
 * @property string|null $email
 * @property Carbon|null $last_used_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class OAuthIdentity extends Model
{
    /** @use HasFactory<OAuthIdentityFactory> */
    use HasFactory, HasUuids;

    protected $table = 'oauth_identities';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
