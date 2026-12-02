<?php

declare(strict_types=1);

namespace App\Infrastructure\Users;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The one place that knows where profile photos live. user_profiles.avatar_path holds a path
 * relative to the configured disk (config/avatars.php), never a URL, so moving the files to
 * another disk or putting a CDN in front of them changes configuration and nothing stored.
 */
final readonly class AvatarStorage
{
    /** Content type (as detected from the bytes) => the extension the stored file gets. */
    public const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private Filesystems $filesystems,
        private Config $config,
    ) {}

    /**
     * Writes the upload under a fresh random name and returns its path on the disk.
     *
     * The name is random rather than derived from the user: a replaced photo gets a new URL,
     * so no client or CDN keeps showing the old one, and the URL of a removed photo cannot be
     * guessed back. The extension comes from the detected content type, never from the name
     * the client sent.
     */
    public function store(UploadedFile $file): string
    {
        $extension = self::EXTENSIONS[(string) $file->getMimeType()] ?? null;

        if ($extension === null) {
            throw new RuntimeException('AvatarStorage::store() was given a file UploadAvatarRequest should have refused.');
        }

        $path = $this->filesystems->disk($this->disk())->putFileAs(
            $this->directory(),
            $file,
            Str::random(40).'.'.$extension,
        );

        if (! is_string($path) || $path === '') {
            throw new RuntimeException("The avatar could not be written to the [{$this->disk()}] disk.");
        }

        return $path;
    }

    /** Best effort: a file that is already gone, or a disk that refuses, is not an error. */
    public function delete(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $this->filesystems->disk($this->disk())->delete($path);
    }

    public function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return $this->filesystems->disk($this->disk())->url($path);
    }

    private function disk(): string
    {
        $disk = $this->config->get('avatars.disk');

        return is_string($disk) && $disk !== '' ? $disk : 'public';
    }

    private function directory(): string
    {
        $directory = $this->config->get('avatars.directory');

        return is_string($directory) && $directory !== '' ? trim($directory, '/') : 'avatars';
    }
}
