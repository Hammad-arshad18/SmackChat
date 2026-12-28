<?php

namespace App\Support;

/** Colours as `#rrggbb`. */
final class Colour
{
    /** What WCAG asks for between small text and what it stands on. */
    private const CONTRAST = 4.5;

    /** The same colour, darker until white on it and it on white can be read. */
    public static function readable(string $hex): string
    {
        $rgb = self::parts($hex);
        while (1.05 / (self::luminance($rgb) + 0.05) < self::CONTRAST) {
            $rgb = array_map(fn (int $part) => (int) floor($part * 0.94), $rgb);
        }

        return self::hex($rgb);
    }

    /** @param  array{int, int, int}  $rgb  how light it is, from 0 to 1 */
    public static function luminance(array $rgb): float
    {
        [$r, $g, $b] = array_map(function (int $part) {
            $share = $part / 255;

            return $share <= 0.03928 ? $share / 12.92 : (($share + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** @param  array{int, int, int}  $rgb */
    public static function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', ...$rgb);
    }

    /** @return array{int, int, int} */
    private static function parts(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }
}
