<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Application\Auth\OAuthIdentityView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OAuthIdentityView
 */
final class OAuthIdentityResource extends JsonResource
{
    /**
     * The provider's account id (`sub`) is not returned: it is of no use to a client and is one
     * more stable identifier on the wire. `can_unlink` is, so a client can disable the unlink
     * control instead of discovering the 409 by trying it.
     *
     * `provider` is published as its string value, never as the native enum: a published enum
     * carries its class docblock into the document (spec §16.2, OpenApiContractTest).
     *
     * The (string) cast on linked_at is for Scramble's --fail-on-unknown, exactly as
     * SessionResource records for its own expiries.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'provider' => $this->provider->value,
            'email' => $this->email,
            /** @format date-time */
            'linked_at' => (string) $this->linkedAt->format(DATE_RFC3339_EXTENDED),
            'can_unlink' => $this->canUnlink,
        ];
    }
}
