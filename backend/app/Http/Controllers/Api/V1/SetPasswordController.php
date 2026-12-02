<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Application\Users\SetInitialPassword;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\SetPasswordRequest;
use App\Http\Resources\Api\V1\UserResource;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response;

final class SetPasswordController
{
    use RequiresAuthenticatedUser;

    // An #[Endpoint] attribute rather than a method docblock, for VerifyEmailController's
    // reason: the docblock is a Scramble harvest position.
    #[Endpoint(
        title: 'Set the first password for an account that has none',
        description: 'For an account registered with an email and a name only, or created through Google or Apple: `has_password` is `false` on the user. Sets the password and returns the user with `has_password: true`. It never replaces an existing password - that is what forgot-password is for.',
    )]
    #[Response(status: 409, description: 'The account already has a password (`code`: `password_already_set`). Use forgot-password to change it.', type: 'array{message: string, code: string}')]
    public function __invoke(SetPasswordRequest $request, SetInitialPassword $setPassword): UserResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /me/password');

        return UserResource::make(
            $setPassword->execute($user, $request->string('password')->toString())->load('profile'),
        );
    }
}
