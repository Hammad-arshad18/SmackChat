<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The document must never scroll past the app. It did, more than once, when a page got a new scroll area. */
class AppFrameTest extends TestCase
{
    public function test_nothing_in_a_page_can_make_the_document_longer(): void
    {
        $shell = $this->rule('.app-shell');

        $this->assertStringContainsString('position: relative;', $shell);
        $this->assertStringContainsString('overflow: clip;', $shell);
        $this->assertStringContainsString('height: 100dvh;', $shell);
    }

    /** The first rule for exactly this selector. */
    private function rule(string $selector): string
    {
        $css = file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');
        $this->assertSame(1, preg_match('/^'.preg_quote($selector, '/').' \{(.*?)^\}/ms', $css, $match), "There is no rule for {$selector}.");

        return $match[1];
    }
}
