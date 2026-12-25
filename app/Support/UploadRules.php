<?php

namespace App\Support;

use finfo;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Which files chat takes, from `smackchat.uploads`. The same for every way a file can come in. */
final class UploadRules
{
    /** How much of a file is read to tell what it is and how large a picture is. */
    public const HEAD_BYTES = 256 * 1024;

    /** The extension, once the name and the size are known to be allowed. */
    public static function accept(string $name, int $size): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (! isset(self::types()[$extension])) {
            self::refuse('Images, videos, PDFs, documents, and ZIP files are supported.');
        }

        if ($size < 1) {
            self::refuse('That file is empty.');
        }

        $limit = self::limit($extension);

        if ($size > $limit) {
            self::refuse('That file is too large. The limit is '.self::label($limit).'.');
        }

        return $extension;
    }

    /** Whether the first bytes are what the extension says. */
    public static function matches(string $extension, string $head): bool
    {
        return Str::is(self::types()[$extension]['contents'] ?? [], self::realType($head));
    }

    public static function mime(string $extension): string
    {
        return self::types()[$extension]['mime'] ?? 'application/octet-stream';
    }

    public static function limit(string $extension): int
    {
        return (int) config('smackchat.uploads.max_bytes.'.(self::types()[$extension]['kind'] ?? 'file'));
    }

    /** @return array<string, int> extension => largest size in bytes, for the app */
    public static function limits(): array
    {
        return collect(self::types())->map(fn (array $type, string $extension) => self::limit($extension))->all();
    }

    public static function refuse(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    private static function realType(string $head): string
    {
        // Word and Excel files are one of these two containers. Naming the exact
        // kind takes more than the first bytes, and finfo guesses differently by version.
        if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06")) {
            return 'application/zip';
        }

        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return 'application/x-ole-storage';
        }

        $type = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($head);

        if ($type === 'application/octet-stream' && substr($head, 4, 4) === 'ftyp') {
            return 'video/mp4';
        }

        // JSON, scripts, mail and the like are still text.
        if (preg_match('#^(application|message)/(?!pdf$)#', $type) && ! str_contains($head, "\0")) {
            return 'text/plain';
        }

        return $type;
    }

    private static function label(int $bytes): string
    {
        return round($bytes / 1024 / 1024, 1).' MB';
    }

    /** @return array<string, array{kind: string, mime: string, contents: array<int, string>}> */
    private static function types(): array
    {
        return config('smackchat.uploads.types');
    }
}
