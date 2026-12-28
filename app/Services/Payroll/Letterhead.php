<?php

namespace App\Services\Payroll;

use App\Models\PayslipDesign;
use App\Support\Colour;
use GdImage;
use Illuminate\Validation\ValidationException;

/** A picture of a company's paper: made into a page of the right size, and looked over for room to write. */
class Letterhead
{
    /** Some 200 dots an inch: sharp on paper, and still a small file. */
    private const WIDTH = 1654;

    private const QUALITY = 88;

    /** Decoded, a picture takes four bytes a dot. */
    private const MOST_DOTS = 16_000_000;

    /** For measuring: two dots a millimetre. */
    private const DOTS = 2;

    /** How far a colour may be from the paper's own and still be a watermark one can write over. */
    private const FAINT = 34;

    /**
     * @return array{jpeg: string, paper: string, measured: array<string, int>|null, accent: string}
     */
    public function read(string $file): array
    {
        [$width, $height] = @getimagesize($file) ?: [0, 0];
        if ($width < 500 || $height < 500 || $width * $height > self::MOST_DOTS) {
            $this->refuse($width * $height > self::MOST_DOTS ? 'That picture is too large. Export the letterhead at a lower resolution.' : 'That picture is too small to print. Use the PDF of your letterhead, or a larger picture.');
        }
        $picture = @imagecreatefromstring((string) file_get_contents($file));
        if (! $picture) {
            $this->refuse('That picture could not be opened.');
        }

        $ratio = $height / $width;
        $paper = collect(PayslipDesign::PAPERS)->sortBy(fn (array $size) => abs($size[1] / $size[0] - $ratio))->keys()->first();
        [$across, $down] = PayslipDesign::PAPERS[$paper];
        if (abs($down / $across - $ratio) > 0.12) {
            $this->refuse('The letterhead has to be one whole upright page, A4 or US Letter.');
        }

        // Always the same kind of file, without whatever else was in the one that was uploaded.
        $page = $this->fit($picture, self::WIDTH, (int) round(self::WIDTH * $down / $across));
        $small = $this->fit($page, (int) round($across * self::DOTS), (int) round($down * self::DOTS));
        ob_start();
        imagejpeg($page, null, self::QUALITY);

        return ['jpeg' => (string) ob_get_clean(), 'paper' => $paper, ...$this->measure($small)];
    }

    /** Smaller, for a model to look at: it pays by the size. */
    public function forModel(string $jpeg): string
    {
        $small = imagescale(imagecreatefromstring($jpeg), 800);
        ob_start();
        imagejpeg($small, null, 80);

        return base64_encode((string) ob_get_clean());
    }

    private function fit(GdImage $picture, int $width, int $height): GdImage
    {
        $page = imagecreatetruecolor($width, $height);
        imagefill($page, 0, 0, imagecolorallocate($page, 255, 255, 255));
        $scale = min($width / imagesx($picture), $height / imagesy($picture));
        [$w, $h] = [(int) round(imagesx($picture) * $scale), (int) round(imagesy($picture) * $scale)];
        imagecopyresampled($page, $picture, intdiv($width - $w, 2), 0, 0, 0, $w, $h, imagesx($picture), imagesy($picture));

        return $page;
    }

    /**
     * The largest part of the page with nothing on it, and the colour there is most of.
     *
     * @return array{measured: array<string, int>|null, accent: string}
     */
    private function measure(GdImage $page): array
    {
        [$width, $height] = [imagesx($page), imagesy($page)];
        $dots = [];
        $counts = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($page, $x, $y);
                $dots[$y][$x] = $rgb;
                // In steps of sixteen, or a scan has a thousand whites.
                $counts[$rgb & 0xF0F0F0] = ($counts[$rgb & 0xF0F0F0] ?? 0) + 1;
            }
        }
        arsort($counts);
        $paper = array_map(fn (int $part) => min(255, $part + 8), self::split(array_key_first($counts)));
        if (Colour::luminance($paper) < 0.6) {
            $this->refuse('The page has to be light enough to read dark text on.');
        }

        $ink = array_map(fn (array $row) => array_map(fn (int $rgb) => $this->differs($rgb, $paper), $row), $dots);
        // A bar down a side runs along most of the page. What is left of it is where the rest is looked for.
        $edge = intdiv($width, 5);
        $bar = fn (int $x) => array_sum(array_column($ink, $x)) > $height * 0.6;
        $left = max([-1, ...array_filter(range(0, $edge), $bar)]) + 1;
        $right = min([$width, ...array_filter(range($width - $edge, $width - 1), $bar)]);

        [$best, $from, $start] = [0, 0, 0];
        for ($y = 0; $y <= $height; $y++) {
            // One dot is dust.
            if ($y === $height || array_sum(array_slice($ink[$y], $left, $right - $left)) > 1) {
                if ($y - $start > $best) {
                    [$best, $from] = [$y - $start, $start];
                }
                $start = $y + 1;
            }
        }

        $mm = fn (int $length) => (int) ceil($length / self::DOTS);
        $enough = $best >= PayslipDesign::ROOM * self::DOTS;

        return [
            // Something is in the middle of the page, and a guess would be worse than saying so.
            'measured' => $enough ? [
                'top' => $mm($from) + ($from > 0 ? 6 : 14),
                'bottom' => $mm($height - $from - $best) + ($from + $best < $height ? 3 : 10),
                'left' => max(14, $mm($left) + 7),
                'right' => max(14, $mm($width - $right) + 7),
            ] : null,
            'accent' => $this->accent($dots),
        ];
    }

    /** @param  array<int, array<int, int>>  $dots */
    private function accent(array $dots): string
    {
        $found = [];
        foreach ($dots as $row) {
            foreach ($row as $rgb) {
                $parts = self::split($rgb);
                // Grey is no colour, and neither is what is nearly white.
                if (max($parts) - min($parts) > 60) {
                    $key = $rgb & 0xE0E0E0;
                    $found[$key] ??= [0, 0, 0, 0];
                    $found[$key] = [$found[$key][0] + 1, $found[$key][1] + $parts[0], $found[$key][2] + $parts[1], $found[$key][3] + $parts[2]];
                }
            }
        }
        usort($found, fn (array $a, array $b) => $b[0] <=> $a[0]);
        [$count, $r, $g, $b] = $found[0] ?? [0, 0, 0, 0];

        return $count < 40 ? '#2b3036' : Colour::hex([intdiv($r, $count), intdiv($g, $count), intdiv($b, $count)]);
    }

    /** @param  array{int, int, int}  $paper */
    private function differs(int $rgb, array $paper): int
    {
        [$r, $g, $b] = self::split($rgb);

        return max(abs($r - $paper[0]), abs($g - $paper[1]), abs($b - $paper[2])) > self::FAINT ? 1 : 0;
    }

    /** @return array{int, int, int} */
    private static function split(int $rgb): array
    {
        return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
    }

    private function refuse(string $why): never
    {
        throw ValidationException::withMessages(['letterhead' => $why]);
    }
}
