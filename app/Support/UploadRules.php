<?php

namespace App\Support;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Which files chat takes, from `smackchat.uploads`, and which the feed takes, from `smackchat.feed`.
 * The same for every way a file can come in.
 */
final class UploadRules
{
    public const CHAT = 'uploads';

    /** Pictures and documents only. */
    public const FEED = 'feed';

    /** What someone is told when the kind of file is not on the list. */
    private const SUPPORTED = [
        self::CHAT => 'Images, videos, PDFs, documents, and ZIP files are supported.',
        self::FEED => 'The feed takes pictures, PDFs, Word, Excel and PowerPoint documents, and text and CSV files.',
    ];

    /** How much of a file is read to tell what it is and how large a picture is. */
    public const HEAD_BYTES = 256 * 1024;

    /** The extension, once the name and the size are known to be allowed. */
    public static function accept(string $name, int $size, string $list = self::CHAT): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (! isset(self::types($list)[$extension])) {
            self::refuse(self::SUPPORTED[$list]);
        }

        if ($size < 1) {
            self::refuse('That file is empty.');
        }

        $limit = self::limit($extension, $list);

        if ($size > $limit) {
            self::refuse('That file is too large. The limit is '.self::label($limit).'.');
        }

        return $extension;
    }

    /**
     * A file that came through this server: its extension and its first bytes, once both are known to be allowed.
     *
     * @return array{string, string}
     */
    public static function acceptFile(UploadedFile $file, string $list = self::CHAT): array
    {
        $extension = self::accept($file->getClientOriginalName(), (int) $file->getSize(), $list);
        $head = (string) file_get_contents($file->getRealPath(), length: self::HEAD_BYTES);

        if (! self::matches($extension, $head, $list)) {
            self::refuse(self::wrongType($extension));
        }

        return [$extension, $head];
    }

    /** Whether the first bytes are what the extension says. */
    public static function matches(string $extension, string $head, string $list = self::CHAT): bool
    {
        return Str::is(self::types($list)[$extension]['contents'] ?? [], self::realType($head));
    }

    public static function mime(string $extension, string $list = self::CHAT): string
    {
        return self::types($list)[$extension]['mime'] ?? 'application/octet-stream';
    }

    /** `image`, `video` or `file`. */
    public static function kind(string $extension, string $list = self::CHAT): string
    {
        return self::types($list)[$extension]['kind'] ?? 'file';
    }

    public static function limit(string $extension, string $list = self::CHAT): int
    {
        return (int) config('smackchat.'.$list.'.max_bytes.'.self::kind($extension, $list));
    }

    /** @return array<string, int> extension => largest size in bytes, for the app */
    public static function limits(string $list = self::CHAT): array
    {
        return collect(self::types($list))->map(fn (array $type, string $extension) => self::limit($extension, $list))->all();
    }

    /** What the person called the file, to show it by: no control characters, and no longer than a row holds. */
    public static function cleanName(string $name): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($name)), -180);
    }

    public static function wrongType(string $extension): string
    {
        return 'That file is not a real .'.$extension.' file.';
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
    private static function types(string $list): array
    {
        return config('smackchat.'.$list.'.types');
    }
}
