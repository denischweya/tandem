<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

final class UploadAvatarRequest extends FormRequest
{
    /** Kilobytes. Equal to PHP's default upload_max_filesize, so a stock runtime accepts it. */
    public const MAX_KILOBYTES = 2048;

    public const MIN_DIMENSION = 64;

    public const MAX_DIMENSION = 2048;

    /**
     * multipart/form-data with one part, `avatar`.
     *
     * `mimetypes` reads the type from the file's bytes (fileinfo), not from the client's
     * Content-Type or file name, so a renamed script or SVG is refused. `dimensions` then
     * requires the bytes to actually parse as an image of a sane size. Clients are expected to
     * crop to a square and downsize before uploading; the limits are generous to that.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'avatar' => [
                'required',
                'file',
                'mimetypes:image/jpeg,image/png,image/webp',
                'max:'.self::MAX_KILOBYTES,
                'dimensions:min_width='.self::MIN_DIMENSION.',min_height='.self::MIN_DIMENSION
                    .',max_width='.self::MAX_DIMENSION.',max_height='.self::MAX_DIMENSION,
            ],
        ];
    }
}
