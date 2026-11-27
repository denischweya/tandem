<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Application\Auth\DeviceDescriptor;
use App\Application\Auth\OAuthProfileHints;
use App\Application\Auth\OAuthSignIn;
use App\Application\Auth\UnknownOAuthProvider;
use App\Domain\Auth\OAuthProvider;
use App\Domain\Shared\TimeZoneId;
use App\Http\Requests\Api\V1\Auth\OAuthSignInRequest;
use App\Http\Resources\Api\V1\SessionResource;
use Dedoc\Scramble\Attributes\Response;

final class OAuthSignInController
{
    // Sign in with a Google or Apple ID token: the same token pair as POST /auth/login, creating
    // the account on first sign-in. {provider} is a plain string resolved here rather than an
    // enum-bound parameter, because a bound enum publishes its own schema into the document
    // (spec §16.2); an unknown provider gets UnknownOAuthProvider's 404.
    //
    // Declared for the reason LoginController gives: every one of these comes from an
    // exception-render closure in bootstrap/app.php or from a limiter inside the use case,
    // and Scramble reaches neither. Each body carries a machine-readable `code` so a client
    // can choose what to say without matching on prose.
    #[Response(status: 401, description: 'The ID token was refused (bad signature, wrong audience or issuer, expired, nonce mismatch), or the account it belongs to is suspended. `code` is `oauth_token_invalid` for a refused token.', type: 'array{message: string, code?: string}')]
    #[Response(status: 404, description: 'The provider is not one this API supports (`apple` or `google`).', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The provider\'s email matches an existing account but the provider does not say the email is verified (`code`: `oauth_email_unverified`), or it belongs to an account that is deleted or suspended (`code`: `oauth_account_unavailable`). No account is linked or created.', type: 'array{message: string, code: string}')]
    #[Response(status: 422, description: 'Validation failed, or the provider gave no email for an identity that is not linked yet (`code`: `oauth_email_missing`).', type: 'array{message: string, code?: string, errors?: array<string, string[]>}')]
    #[Response(status: 429, description: 'Too many refused OAuth sign-ins from this IP address: 10 per 15 minutes. Only refusals are counted. Carries Retry-After.', type: 'array{message: string}')]
    #[Response(status: 503, description: 'This provider is not configured on this server, or its signing keys could not be fetched (`code`: `oauth_provider_unavailable`).', type: 'array{message: string, code: string}')]
    public function __invoke(OAuthSignInRequest $request, string $provider, OAuthSignIn $signIn): SessionResource
    {
        $installId = $request->string('install_id')->toString();
        $timezone = $request->string('timezone')->toString();
        $locale = $request->string('locale')->toString();
        $nonce = $request->string('nonce')->toString();
        $authorizationCode = $request->string('authorization_code')->toString();

        $session = $signIn->execute(
            OAuthProvider::tryFrom($provider) ?? throw new UnknownOAuthProvider,
            $request->string('id_token')->toString(),
            $nonce === '' ? null : $nonce,
            new OAuthProfileHints(
                $this->optional($request->input('given_name')),
                $this->optional($request->input('family_name')),
                $timezone === '' ? null : TimeZoneId::fromString($timezone),
                $locale === '' ? null : $locale,
            ),
            $installId === '' ? null : new DeviceDescriptor($installId, $request->string('platform', 'web')->toString()),
            $request->ip() ?? 'unknown',
            $authorizationCode === '' ? null : $authorizationCode,
        );

        return SessionResource::make($session);
    }

    private function optional(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
