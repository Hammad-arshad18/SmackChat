<?php

namespace App\Support;

use GdImage;

/** Colours as `#rrggbb`. */
final class Colour
{
    /** What WCAG asks for between small text and what it stands on. */
    private const CONTRAST = 4.5;

    /** The same colour, darker until white on it and it on white can be read. */
    public static function readable(string $hex, float $contrast = self::CONTRAST): string
    {
        $rgb = self::parts($hex);
        while (1.05 / (self::luminance($rgb) + 0.05) < $contrast) {
            $rgb = array_map(fn (int $part) => (int) floor($part * 0.94), $rgb);
        }

        return self::hex($rgb);
    }

    /** @param  float  $share  how much of the way to white, from 0 to 1 */
    public static function lighter(string $hex, float $share): string
    {
        return self::hex(array_map(fn (int $part) => (int) round($part + (255 - $part) * $share), self::parts($hex)));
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

    /** The colour there is most of in a picture, or null when it has only greys. */
    public static function main(GdImage $picture): ?string
    {
        imagepalettetotruecolor($picture);
        $found = [];
        for ($y = 0; $y < imagesy($picture); $y++) {
            for ($x = 0; $x < imagesx($picture); $x++) {
                $rgb = imagecolorat($picture, $x, $y);
                $parts = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
                // Grey is no colour, neither is what is nearly white, and what cannot be seen does not count.
                if ((($rgb >> 24) & 0x7F) < 64 && max($parts) - min($parts) > 60) {
                    $key = $rgb & 0xE0E0E0;
                    $found[$key] ??= [0, 0, 0, 0];
                    $found[$key] = [$found[$key][0] + 1, $found[$key][1] + $parts[0], $found[$key][2] + $parts[1], $found[$key][3] + $parts[2]];
                }
            }
        }
        usort($found, fn (array $a, array $b) => $b[0] <=> $a[0]);
        [$count, $r, $g, $b] = $found[0] ?? [0, 0, 0, 0];

        return $count < 40 ? null : self::hex([intdiv($r, $count), intdiv($g, $count), intdiv($b, $count)]);
    }

    /** @return array{int, int, int} */
    private static function parts(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }
}
