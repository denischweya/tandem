<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Infrastructure\Users\AvatarStorage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
final class UserResource extends JsonResource
{
    /**
     * `email_verified` as a boolean, not `email_verified_at` as a timestamp: when the address
     * was confirmed is of no use to any client and is one more piece of personal history on
     * the wire. Every other timestamp this API returns is one a client renders.
     *
     * Read through $this, not through a local copy of $this->resource, because that is the
     * only form PHPStan actually checks here. JsonResource::$resource is declared @var mixed,
     * and @mixin is a fallback for members NOT found on the class - `resource` IS found, so
     * `$user = $this->resource` is mixed, and level 8 does not check property access on mixed
     * (that is level 9's checkExplicitMixed). Measured with a probe: reading a nonexistent
     * property off the local raised nothing, while reading one off $this raised
     * property.notFound. Going through $this is what makes @mixin User above load-bearing, so
     * renaming a model property is caught by `make stan` instead of at runtime.
     *
     * `has_password` is false for an account registered with an email and a name only, or
     * created through Google or Apple, until POST /me/password or a password reset gives it
     * one. Clients use it to offer "set a password"; it says nothing an account's own session
     * should not know.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'email_verified' => $this->email_verified_at !== null,
            'has_password' => $this->hasPassword(),
            'display_name' => $this->profile->display_name,
            // A URL on the configured avatar disk, or null when the user has no photo. Never the
            // stored path: where the files live is configuration, not contract. The @var is for
            // Scramble, which cannot see through resolve() and would otherwise fail the export.
            /** @var string|null */
            'avatar_url' => resolve(AvatarStorage::class)->url($this->profile->avatar_path),
            'timezone' => $this->profile->timezone,
            'locale' => $this->profile->locale,
        ];
    }
}
