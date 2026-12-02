<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Avatar storage
    |--------------------------------------------------------------------------
    |
    | The filesystem disk (config/filesystems.php) profile photos are written to, and the
    | directory inside it. The disk must serve its files publicly: clients load the URL
    | Storage::disk(...)->url() returns with no credentials. Locally and in tests that is the
    | "public" disk (run `artisan storage:link` once); production can name an S3-compatible
    | disk instead by setting AVATAR_DISK=s3 and the AWS_* variables.
    |
    | The upload limits (size, type, dimensions) are deliberately NOT here: they are part of
    | the published contract (openapi.json), so they live as constants on UploadAvatarRequest
    | where no environment variable can change the generated document.
    |
    */

    'disk' => env('AVATAR_DISK', 'public'),

    'directory' => 'avatars',

];
