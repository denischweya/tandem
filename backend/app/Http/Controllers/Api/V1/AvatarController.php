<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Application\Users\RemoveAvatar;
use App\Application\Users\UploadAvatar;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\UploadAvatarRequest;
use App\Http\Resources\Api\V1\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use RuntimeException;

final class AvatarController
{
    use RequiresAuthenticatedUser;

    // Plain comments, not docblocks, for the reason MeController gives: Scramble publishes a
    // method docblock as the operation's summary.
    //
    // POST replaces: a user has one photo, and uploading a second one deletes the first.
    // Answers with the user (200), like PATCH /me, so the client has the new avatar_url
    // without a second request.
    public function store(UploadAvatarRequest $request, UploadAvatar $uploadAvatar): UserResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /me/avatar');

        $file = $request->file('avatar');

        if (! $file instanceof UploadedFile) {
            throw new RuntimeException('POST /me/avatar passed validation without an uploaded file.');
        }

        return UserResource::make($uploadAvatar->execute($user, $file)->load('profile'));
    }

    // The user again rather than 204: the client replaces its cached profile with the answer,
    // exactly as it does after an upload.
    public function destroy(Request $request, RemoveAvatar $removeAvatar): UserResource
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'DELETE /me/avatar');

        return UserResource::make($removeAvatar->execute($user)->load('profile'));
    }
}
