<?php

namespace App\Services;

use App\Support\PictureCompressor;
use App\Support\UploadRules;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Throwable;

/**
 * Makes the pictures of chat and of the feed smaller before they are kept, whichever way they came.
 * A picture that cannot be made smaller, for any reason, is kept as it came.
 */
class Pictures
{
    public function __construct(private FileStore $store) {}

    /**
     * A file that came through this server, before it is stored. The smaller picture is written over
     * the upload itself, which PHP removes when the request ends.
     *
     * @return array{int, string} its size and first bytes as they are now
     */
    public function shrinkUpload(UploadedFile $file, string $type, string $head): array
    {
        $size = (int) $file->getSize();

        if (! $this->isPicture($type)) {
            return [$size, $head];
        }

        try {
            $path = $file->getRealPath();
            $made = PictureCompressor::smaller((string) file_get_contents($path), $type);

            if ($made === null) {
                return [$size, $head];
            }

            if (file_put_contents($path, $made) !== strlen($made)) {
                throw new RuntimeException('The smaller picture could not be written.');
            }

            return [strlen($made), substr($made, 0, UploadRules::HEAD_BYTES)];
        } catch (Throwable) {
            // Half a picture must never be kept.
            UploadRules::refuse('That picture could not be read. Try the upload again.');
        }
    }

    /**
     * A file that an app put in the bucket itself, once it was checked.
     *
     * @return array{int, string} its size and first bytes as they are now
     */
    public function shrinkStored(string $disk, string $path, string $type, int $size, string $head): array
    {
        if (! $this->isPicture($type)) {
            return [$size, $head];
        }

        try {
            $bytes = $this->store->contents($disk, $path);
            $made = $bytes === null || strlen($bytes) !== $size ? null : PictureCompressor::smaller($bytes, $type);

            if ($made === null) {
                return [$size, $head];
            }

            $this->store->replace($disk, $path, $made, $type);

            return [strlen($made), substr($made, 0, UploadRules::HEAD_BYTES)];
        } catch (Throwable) {
            // Storage did not answer in between. What is there is the picture as it came, or the smaller one whole.
            return [$this->store->size($disk, $path), $this->store->head($disk, $path)];
        }
    }

    private function isPicture(string $type): bool
    {
        return config('smackchat.pictures.compress') && in_array($type, ['image/jpeg', 'image/png'], true);
    }
}
