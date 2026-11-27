<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use App\Http\Rules\IanaTimeZone;
use Illuminate\Foundation\Http\FormRequest;

final class OAuthSignInRequest extends FormRequest
{
    /**
     * id_token is capped well above any real Google or Apple token (both are ~1-2 KB) so an
     * oversized body is refused before any base64 or JSON decoding happens.
     *
     * nonce is the RAW nonce. Apple requires it (the client gave Apple its SHA-256); for
     * Google it is optional. That per-provider rule lives in IdTokenVerifier, not here,
     * because it is a property of the provider's configuration rather than of the request.
     *
     * given_name/family_name are Apple's first-authorization name (ADR 0008): Apple gives
     * them to the app once and never puts them in the token. Nullable because Apple reports a
     * withheld name as null, and a client passing that through must not be a 422.
     *
     * authorization_code is Apple's one-time code from the same authorization. When Apple
     * server credentials are configured it is exchanged for a refresh token, kept only so the
     * account's Apple authorization can be revoked on deletion; otherwise, and for Google, it
     * is ignored. Apple's codes are short; the cap only bounds the request.
     *
     * Like LoginRequest, no field comments sit directly above the rules() keys, because
     * Scramble publishes those verbatim as field descriptions.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'id_token' => ['required', 'string', 'max:8192'],
            'nonce' => ['sometimes', 'required', 'string', 'max:255'],
            'given_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'family_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            /** An IANA time zone identifier, used only if this sign-in creates the account. */
            'timezone' => ['sometimes', 'required', 'string', new IanaTimeZone],
            'locale' => ['sometimes', 'required', 'string', 'max:10'],
            'install_id' => ['sometimes', 'required', 'string', 'max:255'],
            'platform' => ['sometimes', 'required', 'string', 'in:ios,android,web'],
            'authorization_code' => ['sometimes', 'required', 'string', 'max:2048'],
        ];
    }
}
