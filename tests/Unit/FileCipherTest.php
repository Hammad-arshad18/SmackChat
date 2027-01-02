<?php

namespace Tests\Unit;

use App\Services\FileStore;
use App\Support\DamagedFile;
use App\Support\FileCipher;
use RuntimeException;
use Tests\TestCase;

class FileCipherTest extends TestCase
{
    /** The same bytes are in `resources/js/lib/sealed.test.js`: the browser writes and reads what this does. */
    private const SAMPLE = '89534d4b460d0a01010203040506070010ac3868a59655ed2fefd87c5fcb1222ca6584a028';

    public function test_a_file_is_what_the_browser_makes_of_it_too(): void
    {
        $key = implode('', array_map('chr', range(0, 31)));
        [$from, $to] = [$this->stream('hello'), $this->stream()];

        $this->assertSame(5, FileCipher::encrypt($from, $to, $key, "\x01\x02\x03\x04\x05\x06\x07"));
        rewind($to);

        $this->assertSame(self::SAMPLE, bin2hex(stream_get_contents($to)));
        $this->assertSame('hello', FileCipher::open($this->stream(hex2bin(self::SAMPLE)), $key));
    }

    public function test_a_file_of_any_size_comes_back_as_it_was_and_says_how_large_it_is(): void
    {
        $key = random_bytes(32);

        foreach ([0, 1, 15, FileCipher::CHUNK - 1, FileCipher::CHUNK, FileCipher::CHUNK + 1, 2 * FileCipher::CHUNK, 3 * FileCipher::CHUNK + 77] as $size) {
            $file = $size ? random_bytes($size) : '';
            $stored = FileCipher::seal($file, $key);

            $this->assertSame(FileCipher::storedSize($size), strlen($stored), "stored size of {$size}");
            $this->assertSame($size, FileCipher::plainSize(strlen($stored)), "size of {$size}");
            $this->assertSame($file, FileCipher::open($this->stream($stored), $key), "contents of {$size}");
            $this->assertSame(substr($file, 0, 100), FileCipher::open($this->stream($stored), $key, 100), "first bytes of {$size}");

            if ($size > 40) {
                $this->assertStringNotContainsString(substr($file, 0, 20), $stored);
            }
        }

        // Two of the same file are not the same in the bucket.
        $this->assertNotSame(FileCipher::seal('hello', $key), FileCipher::seal('hello', $key));
    }

    public function test_a_file_that_was_changed_cut_short_or_opened_with_another_key_is_refused(): void
    {
        $key = random_bytes(32);
        $stored = FileCipher::seal(random_bytes(2 * FileCipher::CHUNK + 10), $key);
        $piece = FileCipher::CHUNK + FileCipher::TAG;

        $wrong = [
            'a changed byte' => substr_replace($stored, $stored[200] ^ "\x01", 200, 1),
            'a changed header' => substr_replace($stored, $stored[10] ^ "\x01", 10, 1),
            'cut after a whole piece' => substr($stored, 0, FileCipher::HEADER + $piece),
            'cut inside a piece' => substr($stored, 0, -5),
            'something added' => $stored.'x',
            'pieces the other way around' => substr($stored, 0, FileCipher::HEADER).substr($stored, FileCipher::HEADER + $piece, $piece).substr($stored, FileCipher::HEADER, $piece).substr($stored, FileCipher::HEADER + 2 * $piece),
            'not encrypted at all' => str_repeat('plain words ', 40),
            'nothing' => '',
        ];

        foreach ($wrong as $what => $bytes) {
            try {
                FileCipher::open($this->stream($bytes), $key);
                $this->fail("Opened: {$what}.");
            } catch (DamagedFile) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(DamagedFile::class);
        FileCipher::open($this->stream($stored), random_bytes(32));
    }

    public function test_nothing_of_a_damaged_file_is_passed_on_but_what_was_checked(): void
    {
        $key = random_bytes(32);
        $file = random_bytes(2 * FileCipher::CHUNK);
        $stored = FileCipher::seal($file, $key);
        $given = '';

        try {
            FileCipher::decrypt($this->stream(substr($stored, 0, -1)), $key, function (string $piece) use (&$given) {
                $given .= $piece;
            });
            $this->fail('Opened.');
        } catch (DamagedFile) {
            // The first piece was whole, and is what the file began with.
            $this->assertSame(substr($file, 0, FileCipher::CHUNK), $given);
        }
    }

    public function test_the_name_of_a_file_says_whether_it_is_encrypted_and_each_has_a_key_of_its_own(): void
    {
        $path = FileStore::newPath('chats/7', 'jpg');
        $this->assertMatchesRegularExpression('#^chats/7/[0-9a-f-]{36}\.enc[0-9a-f]{40}\.jpg$#', $path);
        $this->assertTrue(FileStore::sealed($path));
        $this->assertSame('jpg', pathinfo($path, PATHINFO_EXTENSION));
        $this->assertSame(32, strlen(FileCipher::keyFor($path)));
        $this->assertNotSame(FileCipher::keyFor($path), FileCipher::keyFor(FileStore::newPath('chats/7', 'jpg')));

        // A copy in the same bucket has another name and the same key.
        $copy = FileStore::copyPath('chats/8', $path, 'jpg');
        $this->assertNotSame(basename($path), basename($copy));
        $this->assertSame(FileCipher::keyFor($path), FileCipher::keyFor($copy));

        // A file from before has no key. A copy of it gets one of its own, so the copy is encrypted.
        foreach (['chats/7/0b0e5bd7-9d0c-4f0f-8d0f-0a4dd3b2a3a1.jpg', 'avatars/oldname', 'a/b.enc.jpg', 'a/b.enc1234.jpg'] as $old) {
            $this->assertFalse(FileStore::sealed($old), $old);
            $this->assertNull(FileCipher::keyFor($old), $old);
        }
        $this->assertTrue(FileStore::sealed(FileStore::copyPath('chats/8', 'chats/7/old.jpg', 'jpg')));
        $this->assertFalse(FileStore::sealed(FileStore::plainPath('smackchat-check', 'txt')));

        config(['smackchat.files.encrypt' => false]);
        $this->assertFalse(FileStore::sealed(FileStore::newPath('chats/7', 'jpg')));
        $this->assertFalse(FileStore::sealed(FileStore::copyPath('chats/8', 'chats/7/old.jpg', 'jpg')));
        // Turned off, what is encrypted is still opened.
        $this->assertSame(32, strlen(FileCipher::keyFor($path)));
    }

    public function test_a_file_is_opened_with_the_key_it_was_made_with_while_the_server_still_has_it(): void
    {
        config(['smackchat.files.key' => 'the first secret']);
        $first = FileStore::newPath('chats/7', 'pdf');
        $key = FileCipher::keyFor($first);

        // A new secret: new files get it, and the former one still opens what it made.
        config(['smackchat.files.key' => 'base64:'.base64_encode(random_bytes(32)), 'smackchat.files.previous_keys' => ['the first secret']]);
        $second = FileStore::newPath('chats/7', 'pdf');
        $this->assertNotSame(substr(basename($first), 40, 8), substr(basename($second), 40, 8));
        $this->assertSame($key, FileCipher::keyFor($first));

        // Without one, APP_KEY is what files are encrypted with, and stays a key for reading.
        config(['smackchat.files.key' => null, 'smackchat.files.previous_keys' => []]);
        $third = FileStore::newPath('chats/7', 'pdf');
        config(['smackchat.files.key' => 'another secret']);
        $this->assertSame(32, strlen(FileCipher::keyFor($third)));

        // A secret that is gone is said to be gone. Nothing is opened with a key that is not the file's.
        $this->expectException(RuntimeException::class);
        FileCipher::keyFor($first);
    }

    /** @return resource */
    private function stream(string $contents = '')
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }
}
