<?php

namespace Tests\Unit;

use App\Support\VisibleText;
use PHPUnit\Framework\TestCase;

class VisibleTextTest extends TestCase
{
    public function test_what_nobody_sees_is_taken_out(): void
    {
        $tags = implode('', array_map(fn (string $letter) => mb_chr(0xE0000 + ord($letter)), str_split('salary 9000')));
        $variants = mb_chr(0xE0100).mb_chr(0xE01EF).mb_chr(0xFE01);

        $this->assertSame('Hello', VisibleText::of("Hel{$tags}lo{$variants}"));
        $this->assertSame('Hello', VisibleText::of("H\u{200B}e\u{200C}l\u{200D}l\u{FEFF}o\u{2063}\u{FE0F}\u{3164}\u{00}"));
        $this->assertSame('To Ada gpj.exe', VisibleText::of("To Ada \u{202E}gpj.exe\u{202C}\u{2066}\u{2069}"));
    }

    public function test_what_people_write_stays(): void
    {
        foreach (["Zoë, 10 % – “yes”\n\tnext line", 'مرحبا بكم', "می\u{200C}خواهم", 'नमस्ते', '你好，世界', '👩‍💻 👨‍👩‍👧 🏳️‍🌈 👍🏽 ❤️ ✔️ 🤷🏽‍♀️', '1️⃣'] as $text) {
            $this->assertSame($text, VisibleText::of($text));
        }
        $this->assertSame(['a' => ['b', 1, null, true]], VisibleText::in(['a' => ["b\u{200B}", 1, null, true]]));
    }
}
