<?php

namespace Tests\Support;

/** Pictures for tests of uploads, made here: a photo has to have something in it for a quality to matter. */
final class TestPictures
{
    /** A JPEG with detail in it, written at `$quality`. */
    public static function jpeg(int $quality = 95, int $width = 320, int $height = 200): string
    {
        return self::written(fn () => imagejpeg(self::scene($width, $height, grain: 2), null, $quality));
    }

    /** A PNG that is packed badly, as some apps write them. */
    public static function png(int $width = 320, int $height = 200, bool $transparent = false): string
    {
        $image = self::scene($width, $height, $transparent);
        imagealphablending($image, false);
        imagesavealpha($image, $transparent);

        return self::written(fn () => imagepng($image, null, 1, PNG_NO_FILTER));
    }

    /** The JPEG with a part put in right after its start: `Exif` for how the camera was held, or a colour profile. */
    public static function withPart(string $jpeg, int $marker, string $data): string
    {
        return substr($jpeg, 0, 2)."\xFF".chr($marker).pack('n', strlen($data) + 2).$data.substr($jpeg, 2);
    }

    /** What a camera writes when it was held in way `$turn` (1 to 8). */
    public static function exif(int $turn): string
    {
        return "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01".pack('n', $turn)."\0\0\0\0\0\0";
    }

    /** The PNG with a chunk put in after its header. */
    public static function withChunk(string $png, string $name, string $data): string
    {
        return substr($png, 0, 33).pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data)).substr($png, 33);
    }

    private static function scene(int $width, int $height, bool $transparent = false, int $grain = 0): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        mt_srand(7);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $noise = mt_rand(-$grain, $grain);
                $colour = [
                    max(0, min(255, (int) (255 * $x / $width) + $noise)),
                    max(0, min(255, (int) (255 * $y / $height) + $noise)),
                    max(0, min(255, 128 + (int) (100 * sin($x / 9) * cos($y / 7)) + $noise)),
                ];
                imagesetpixel($image, $x, $y, $transparent
                    ? imagecolorallocatealpha($image, $colour[0], $colour[1], $colour[2], ($x + $y) % 128)
                    : ($colour[0] << 16) | ($colour[1] << 8) | $colour[2]);
            }
        }

        // The top left is red, so a test can see which way the picture was turned.
        imagefilledrectangle($image, 0, 0, (int) ($width / 4), (int) ($height / 4), $transparent ? imagecolorallocatealpha($image, 255, 0, 0, 0) : 0xFF0000);

        return $image;
    }

    private static function written(callable $write): string
    {
        ob_start();
        $write();

        return (string) ob_get_clean();
    }
}
