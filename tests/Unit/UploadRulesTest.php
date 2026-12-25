<?php

namespace Tests\Unit;

use App\Support\UploadRules;
use Tests\TestCase;

class UploadRulesTest extends TestCase
{
    public function test_contents_have_to_fit_the_extension(): void
    {
        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600);
        $mp4 = "\0\0\0\x20ftypisom\0\0\x02\0isomiso2avc1mp41".str_repeat("\0", 64);
        $mov = "\0\0\0\x14ftypqt  \0\0\x02\0qt  ".str_repeat("\0", 64);

        $right = [
            ['jpg', "\xFF\xD8\xFF\xE0\0\x10JFIF\0\x01"], ['gif', 'GIF89a'.str_repeat("\0", 20)],
            ['mp4', $mp4], ['mov', $mov], ['pdf', "%PDF-1.7\n"],
            ['docx', "PK\x03\x04\x14\0"], ['xlsx', "PK\x03\x04\x14\0"], ['zip', "PK\x05\x06".str_repeat("\0", 18)],
            ['doc', $ole], ['xls', $ole], ['doc', '{\rtf1\ansi Hello}'],
            ['txt', 'Hello'], ['log', '{"level":"info"}'], ['md', "# Title\n\ntext"], ['csv', "name,hours\nAda,8\n"], ['csv', "name\nJos\xE9\n"],
        ];
        foreach ($right as [$extension, $head]) {
            $this->assertTrue(UploadRules::matches($extension, $head), $extension.' '.bin2hex(substr($head, 0, 12)));
        }

        $wrong = [['jpg', '%PDF-1.7'], ['pdf', '<html></html>'], ['zip', 'hello'], ['txt', "%PDF-1.7\n"], ['txt', "\x7FELF\x02\x01\x01".str_repeat("\0", 60)], ['mp4', 'hello'], ['png', '<svg xmlns="http://www.w3.org/2000/svg"/>']];
        foreach ($wrong as [$extension, $head]) {
            $this->assertFalse(UploadRules::matches($extension, $head), $extension);
        }
    }

    public function test_every_type_has_a_limit(): void
    {
        foreach (UploadRules::limits() as $extension => $limit) {
            $this->assertGreaterThan(0, $limit, $extension);
        }
    }
}
