<?php

namespace App\Support;

use GdImage;
use Throwable;

/**
 * Makes a picture a smaller file of the same type and the same size in points, or leaves it alone.
 *
 * A JPEG is written again at `smackchat.pictures.jpeg_quality`, turned the way its camera note says
 * and with its colour profile put back. A PNG is packed again and keeps every point as it was. The
 * answer is null whenever the result would not be clearly smaller, so a picture that was compressed
 * before is not compressed a second time, and whenever anything about the file is unusual.
 * GIF and WebP are never touched: they can move, and are small already.
 */
final class PictureCompressor
{
    /** PNG chunks that say how the colours are meant, copied as they are. */
    private const PNG_COLOUR = ['iCCP', 'sRGB', 'gAMA', 'cHRM', 'cICP'];

    private const PNG_START = "\x89PNG\r\n\x1a\n";

    /** The same picture as a smaller file, or null to keep the one that came. */
    public static function smaller(string $bytes, string $type): ?string
    {
        if (! config('smackchat.pictures.compress') || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        try {
            $made = match ($type) {
                'image/jpeg' => self::jpeg($bytes),
                'image/png' => self::png($bytes),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }

        $most = strlen($bytes) * (100 - (int) config('smackchat.pictures.least_saving')) / 100;

        return $made !== null && strlen($made) <= $most ? $made : null;
    }

    private static function jpeg(string $bytes): ?string
    {
        $quality = (int) config('smackchat.pictures.jpeg_quality');
        $size = @getimagesizefromstring($bytes);

        // CMYK is for print: its colours would not survive.
        if (! $size || $size[2] !== IMAGETYPE_JPEG || ($size['channels'] ?? 3) === 4) {
            return null;
        }

        // Written at this quality or below before: again would only make it worse.
        $was = self::jpegQuality($bytes);
        $turn = self::orientation($bytes);

        if ($was === null || $was <= $quality || $turn === null || ! self::fits($size[0], $size[1], strlen($bytes), $turn > 1)) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        if (! $image) {
            return null;
        }

        $image = self::upright($image, $turn);
        imageinterlace($image, true);
        $made = self::written(fn () => imagejpeg($image, null, $quality));

        return $made === null ? null : self::withProfile($made, self::jpegProfile($bytes));
    }

    private static function png(string $bytes): ?string
    {
        if (! str_starts_with($bytes, self::PNG_START) || substr($bytes, 12, 4) !== 'IHDR') {
            return null;
        }

        $width = unpack('N', substr($bytes, 16, 4))[1];
        $height = unpack('N', substr($bytes, 20, 4))[1];
        $depth = ord($bytes[24]);
        $kind = ord($bytes[25]);
        $chunks = self::pngChunks($bytes);

        // Only plain colour, with or without transparency, 8 bits each: what is written back is then
        // the same points. Not a picture that moves, and not one with a single see-through colour.
        if ($chunks === null || $depth !== 8 || ! in_array($kind, [2, 6], true) || isset($chunks['acTL']) || isset($chunks['tRNS'])
            || ! self::fits($width, $height, strlen($bytes), false)) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        if (! $image) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, $kind === 6);
        $made = self::written(fn () => imagepng($image, null, (int) config('smackchat.pictures.png_level')));

        if ($made === null || substr($made, 12, 4) !== 'IHDR') {
            return null;
        }

        // Not one that the encoder wrote itself: a PNG may have each only once.
        $colour = implode('', array_diff_key(array_intersect_key($chunks, array_flip(self::PNG_COLOUR)), self::pngChunks($made) ?? []));

        // Straight after the header, where these have to stand.
        return substr($made, 0, 33).$colour.substr($made, 33);
    }

    /**
     * The chunks of a PNG before its picture data, by name, each as it is in the file.
     *
     * @return array<string, string>|null
     */
    private static function pngChunks(string $bytes): ?array
    {
        $chunks = [];
        $at = 8;
        $end = strlen($bytes);

        while ($at + 12 <= $end) {
            $length = unpack('N', substr($bytes, $at, 4))[1];
            $name = substr($bytes, $at + 4, 4);

            if ($name === 'IDAT') {
                return $chunks;
            }

            if ($at + 12 + $length > $end) {
                return null;
            }

            $chunks[$name] = ($chunks[$name] ?? '').substr($bytes, $at, 12 + $length);
            $at += 12 + $length;
        }

        return null;
    }

    /**
     * The parts of a JPEG before its picture data.
     *
     * @return list<array{int, string}>|null marker and what it holds
     */
    private static function jpegParts(string $bytes): ?array
    {
        $parts = [];
        $at = 2;
        $end = strlen($bytes);

        while ($at + 4 <= $end && $bytes[$at] === "\xFF") {
            $marker = ord($bytes[$at + 1]);

            if ($marker === 0xDA) {
                return $parts;
            }

            $length = unpack('n', substr($bytes, $at + 2, 2))[1];

            if ($length < 2 || $at + 2 + $length > $end) {
                return null;
            }

            $parts[] = [$marker, substr($bytes, $at + 4, $length - 2)];
            $at += 2 + $length;
        }

        return null;
    }

    /**
     * The quality a JPEG was written at, 1 to 100, worked back from its first table the way
     * libjpeg makes one. Null when it has none we can read.
     */
    private static function jpegQuality(string $bytes): ?int
    {
        // The standard table for brightness, which every quality is a multiple of.
        $standard = [16, 11, 10, 16, 24, 40, 51, 61, 12, 12, 14, 19, 26, 58, 60, 55, 14, 13, 16, 24, 40, 57, 69, 56, 14, 17, 22, 29, 51, 87, 80, 62,
            18, 22, 37, 56, 68, 109, 103, 77, 24, 35, 55, 64, 81, 104, 113, 92, 49, 64, 78, 87, 103, 121, 120, 101, 72, 92, 95, 98, 112, 100, 103, 99];

        foreach (self::jpegParts($bytes) ?? [] as [$marker, $data]) {
            if ($marker !== 0xDB) {
                continue;
            }

            // One part can hold several tables: the first byte of each says which one it is and how wide.
            for ($at = 0; $at < strlen($data); $at += 1 + $length) {
                $wide = ord($data[$at]) >> 4 === 1;
                $length = $wide ? 128 : 64;
                $table = array_values(unpack($wide ? 'n64' : 'C64', substr($data, $at + 1, $length)) ?: []);

                if ((ord($data[$at]) & 15) !== 0 || count($table) !== 64) {
                    continue;
                }

                $scale = 100 * array_sum($table) / array_sum($standard);

                return (int) max(1, min(100, round($scale <= 100 ? (200 - $scale) / 2 : 5000 / $scale)));
            }
        }

        return null;
    }

    /** How the camera held the picture, 1 to 8. Null when that cannot be told, and then the file is left alone. */
    private static function orientation(string $bytes): ?int
    {
        foreach (self::jpegParts($bytes) ?? [] as [$marker, $data]) {
            if ($marker !== 0xE1 || ! str_starts_with($data, "Exif\0\0")) {
                continue;
            }

            $tiff = substr($data, 6);
            $order = substr($tiff, 0, 2);

            if (! in_array($order, ['II', 'MM'], true) || strlen($tiff) < 14) {
                return null;
            }

            [$short, $long] = $order === 'II' ? ['v', 'V'] : ['n', 'N'];
            $at = unpack($long, substr($tiff, 4, 4))[1];

            if ($at + 2 > strlen($tiff)) {
                return null;
            }

            $entries = unpack($short, substr($tiff, $at, 2))[1];

            for ($entry = 0; $entry < $entries; $entry++) {
                $row = substr($tiff, $at + 2 + 12 * $entry, 12);

                if (strlen($row) < 12) {
                    return null;
                }

                if (unpack($short, $row)[1] === 0x0112) {
                    $value = unpack($short, substr($row, 8, 2))[1];

                    return $value >= 1 && $value <= 8 ? $value : null;
                }
            }

            return 1;
        }

        return 1;
    }

    private static function upright(GdImage $image, int $turn): GdImage
    {
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$turn] ?? 0;

        if ($angle) {
            $image = imagerotate($image, $angle, 0) ?: $image;
        }

        if (in_array($turn, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /** The colour profile of a JPEG, as the parts that hold it. Without it wide colours would turn dull. */
    private static function jpegProfile(string $bytes): string
    {
        $profile = '';

        foreach (self::jpegParts($bytes) ?? [] as [$marker, $data]) {
            if ($marker === 0xE2 && str_starts_with($data, "ICC_PROFILE\0")) {
                $profile .= "\xFF\xE2".pack('n', strlen($data) + 2).$data;
            }
        }

        return $profile;
    }

    private static function withProfile(string $jpeg, string $profile): string
    {
        if ($profile === '') {
            return $jpeg;
        }

        // After the first part that the encoder wrote, if it wrote that one.
        $at = substr($jpeg, 2, 2) === "\xFF\xE0" ? 4 + unpack('n', substr($jpeg, 4, 2))[1] : 2;

        return substr($jpeg, 0, $at).$profile.substr($jpeg, $at);
    }

    /** What a GD function prints, or null when it failed. */
    private static function written(callable $write): ?string
    {
        ob_start();

        try {
            $done = $write();
        } finally {
            $made = (string) ob_get_clean();
        }

        return $done && $made !== '' ? $made : null;
    }

    /**
     * Whether the picture can be opened: every point of it takes four bytes of memory, twice while it
     * is turned. A request may take up to `smackchat.pictures.memory_mb` for this; a picture that
     * needs more is kept as it came.
     */
    private static function fits(int $width, int $height, int $bytes, bool $turned): bool
    {
        $points = $width * $height;

        if ($points < 1 || $points > (int) config('smackchat.pictures.max_pixels')) {
            return false;
        }

        $limit = self::memoryLimit();
        $needs = memory_get_usage() + (int) ($points * 4.5) * ($turned ? 2 : 1) + $bytes * 2 + 16 * 1024 * 1024;

        if ($limit === null || $needs < $limit) {
            return true;
        }

        $most = (int) config('smackchat.pictures.memory_mb');

        return $needs < $most * 1024 * 1024 && @ini_set('memory_limit', $most.'M') !== false && (self::memoryLimit() ?? PHP_INT_MAX) > $needs;
    }

    private static function memoryLimit(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));

        if ($limit === '' || $limit === '-1') {
            return null;
        }

        $unit = strtolower(substr($limit, -1));

        return (int) $limit * (['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3][$unit] ?? 1);
    }
}
