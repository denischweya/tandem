<?php

declare(strict_types=1);

namespace App\Application\Users;

use App\Infrastructure\Users\AvatarStorage;
use App\Models\User;

final readonly class RemoveAvatar
{
    public function __construct(private AvatarStorage $avatars) {}

    /**
     * Idempotent: removing a photo that is not there is a success, not an error. The row is
     * cleared before the file is deleted, so a profile never points at a missing file.
     */
    public function execute(User $user): User
    {
        $profile = $user->profile;
        $previous = $profile->avatar_path;

        if ($previous !== null) {
            $profile->avatar_path = null;
            $profile->save();

            $this->avatars->delete($previous);
        }

        return $user->refresh();
    }
}
