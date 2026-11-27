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
 * @property string|null $provider_refresh_token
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

    /** Never serialised: it is a revocable credential for the user's Apple account. */
    protected $hidden = ['provider_refresh_token'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'provider_refresh_token' => 'encrypted',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
