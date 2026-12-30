<?php

namespace Tests\Unit;

use App\Support\PictureCompressor;
use Tests\Support\TestPictures;
use Tests\TestCase;

class PictureCompressorTest extends TestCase
{
    public function test_a_photo_gets_smaller_and_stays_the_same_size_in_points(): void
    {
        $photo = TestPictures::jpeg(95);
        $made = PictureCompressor::smaller($photo, 'image/jpeg');

        $this->assertNotNull($made);
        $this->assertLessThan(strlen($photo) * 0.9, strlen($made));
        $this->assertSame([320, 200, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($made), 0, 3));
        // A drawn picture with hard edges is the worst there is for a JPEG: a real photo comes out near 45.
        $this->assertGreaterThan(34, $this->likeness($photo, $made), 'The picture changed too much.');

        // Never twice: each time would take a little more away.
        $this->assertNull(PictureCompressor::smaller($made, 'image/jpeg'));
    }

    public function test_a_photo_that_was_compressed_before_is_left_alone(): void
    {
        $this->assertNull(PictureCompressor::smaller(TestPictures::jpeg(85), 'image/jpeg'));
        $this->assertNull(PictureCompressor::smaller(TestPictures::jpeg(60), 'image/jpeg'));
    }

    public function test_a_photo_is_turned_the_way_its_camera_held_it(): void
    {
        // 6: the camera was held upright, so what the file has in its top left belongs in the top right.
        $made = PictureCompressor::smaller(TestPictures::withPart(TestPictures::jpeg(95), 0xE1, TestPictures::exif(6)), 'image/jpeg');

        $this->assertNotNull($made);
        $image = imagecreatefromstring($made);
        $this->assertSame([200, 320], [imagesx($image), imagesy($image)]);
        $this->assertTrue($this->red(imagecolorat($image, 190, 10)), 'The red corner is not in the top right.');
        $this->assertFalse($this->red(imagecolorat($image, 10, 10)));
        $this->assertStringNotContainsString('Exif', substr($made, 0, 400), 'The note would turn the picture a second time.');

        // 3: upside down.
        $image = imagecreatefromstring(PictureCompressor::smaller(TestPictures::withPart(TestPictures::jpeg(95), 0xE1, TestPictures::exif(3)), 'image/jpeg'));
        $this->assertTrue($this->red(imagecolorat($image, 310, 190)));

        // A note that cannot be read: nobody knows which way is up, so the file stays as it is.
        $this->assertNull(PictureCompressor::smaller(TestPictures::withPart(TestPictures::jpeg(95), 0xE1, "Exif\0\0XX"), 'image/jpeg'));
    }

    public function test_a_photo_keeps_its_colour_profile(): void
    {
        $profile = "ICC_PROFILE\0\x01\x01".str_repeat('p', 300);
        $made = PictureCompressor::smaller(TestPictures::withPart(TestPictures::jpeg(95), 0xE2, $profile), 'image/jpeg');

        $this->assertNotNull($made);
        $this->assertStringContainsString($profile, $made);
        $this->assertNotFalse(imagecreatefromstring($made));
    }

    public function test_a_png_is_packed_again_with_every_point_as_it_was(): void
    {
        foreach ([false, true] as $transparent) {
            $png = TestPictures::withChunk(TestPictures::png(transparent: $transparent), 'gAMA', pack('N', 45455));
            $made = PictureCompressor::smaller($png, 'image/png');

            $this->assertNotNull($made);
            $this->assertLessThan(strlen($png) * 0.9, strlen($made));
            $this->assertSame(1, substr_count($made, 'gAMA'), 'How its colours are meant has to stay.');

            [$before, $after] = [imagecreatefromstring($png), imagecreatefromstring($made)];
            for ($y = 0; $y < 200; $y += 3) {
                for ($x = 0; $x < 320; $x += 3) {
                    $this->assertSame(imagecolorat($before, $x, $y), imagecolorat($after, $x, $y));
                }
            }

            $this->assertNull(PictureCompressor::smaller($made, 'image/png'));
        }
    }

    public function test_what_could_lose_something_is_left_alone(): void
    {
        $png = TestPictures::png();

        // A PNG that moves, and one with 16 bits for each colour.
        $this->assertNull(PictureCompressor::smaller(TestPictures::withChunk($png, 'acTL', pack('NN', 2, 0)), 'image/png'));
        $this->assertNull(PictureCompressor::smaller(substr_replace($png, "\x10", 24, 1), 'image/png'));

        // Other kinds, and what is not a picture at all.
        $this->assertNull(PictureCompressor::smaller('GIF89a'.str_repeat("\0", 40), 'image/gif'));
        $this->assertNull(PictureCompressor::smaller(TestPictures::jpeg(95), 'image/webp'));
        $this->assertNull(PictureCompressor::smaller("\xFF\xD8\xFF\xE0 not a photo", 'image/jpeg'));
        $this->assertNull(PictureCompressor::smaller('', 'image/png'));

        // Too many points to open.
        config(['smackchat.pictures.max_pixels' => 1000]);
        $this->assertNull(PictureCompressor::smaller(TestPictures::jpeg(95), 'image/jpeg'));
    }

    public function test_it_can_be_turned_off(): void
    {
        config(['smackchat.pictures.compress' => false]);

        $this->assertNull(PictureCompressor::smaller(TestPictures::jpeg(95), 'image/jpeg'));
    }

    /** How alike two pictures are, in dB (PSNR). Higher is closer. */
    private function likeness(string $one, string $other): float
    {
        [$a, $b, $sum, $count] = [imagecreatefromstring($one), imagecreatefromstring($other), 0, 0];

        for ($y = 0; $y < imagesy($a); $y += 2) {
            for ($x = 0; $x < imagesx($a); $x += 2) {
                foreach ([16, 8, 0] as $shift) {
                    $sum += ((imagecolorat($a, $x, $y) >> $shift & 255) - (imagecolorat($b, $x, $y) >> $shift & 255)) ** 2;
                    $count++;
                }
            }
        }

        return 10 * log10(255 * 255 / max($sum / $count, 1e-9));
    }

    private function red(int $colour): bool
    {
        return ($colour >> 16 & 255) > 200 && ($colour >> 8 & 255) < 80 && ($colour & 255) < 80;
    }
}
