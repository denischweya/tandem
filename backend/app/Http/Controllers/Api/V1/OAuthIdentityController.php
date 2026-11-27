<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Application\Auth\ListOAuthIdentities;
use App\Application\Auth\OAuthIdentityNotLinked;
use App\Application\Auth\UnlinkOAuthIdentity;
use App\Domain\Auth\OAuthProvider;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Resources\Api\V1\OAuthIdentityResource;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class OAuthIdentityController
{
    use RequiresAuthenticatedUser;

    // The Google and Apple accounts linked to the signed-in user. Line comments, not docblocks,
    // on both actions: Scramble publishes an action's docblock as the operation summary, and
    // OpenApiContractTest pins every published string.
    public function index(Request $request, ListOAuthIdentities $listIdentities): AnonymousResourceCollection
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'GET /me/identities');

        return OAuthIdentityResource::collection($listIdentities->execute($user));
    }

    // Unlink a provider. Refused when it would leave the account with no way to sign in. A
    // {provider} that is not apple|google cannot be linked, so it is the same 404.
    #[ResponseDoc(status: 404, description: 'No identity from this provider is linked to the account.', type: 'array{message: string}')]
    #[ResponseDoc(status: 409, description: 'This is the account\'s only way to sign in: no password is set and no other provider is linked (`code`: `oauth_last_sign_in_method`). Set a password through forgot-password, or link another provider, first.', type: 'array{message: string, code: string}')]
    public function destroy(Request $request, string $provider, UnlinkOAuthIdentity $unlink): Response
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'DELETE /me/identities/{provider}');

        $unlink->execute($user, OAuthProvider::tryFrom($provider) ?? throw new OAuthIdentityNotLinked);

        return response()->noContent();
    }
}
