<?php

declare(strict_types=1);

namespace App\Application\Users;

use App\Infrastructure\Users\AvatarStorage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Throwable;

final readonly class UploadAvatar
{
    public function __construct(private AvatarStorage $avatars) {}

    /**
     * New file first, then the row, then the old file. In that order a failure at any step
     * leaves the profile pointing at a file that exists: a failed write changes nothing, a
     * failed save removes the file it just wrote, and the previous photo is only deleted once
     * nothing refers to it.
     */
    public function execute(User $user, UploadedFile $file): User
    {
        $profile = $user->profile;
        $previous = $profile->avatar_path;

        $path = $this->avatars->store($file);

        try {
            $profile->avatar_path = $path;
            $profile->save();
        } catch (Throwable $e) {
            $this->avatars->delete($path);

            throw $e;
        }

        if ($previous !== $path) {
            $this->avatars->delete($previous);
        }

        return $user->refresh();
    }
}
