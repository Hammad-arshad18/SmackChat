<?php

namespace App\Support;

use Throwable;
use ZipArchive;

/** The words of a CV, for screening. A PDF or a picture is read in the browser; a Word file here. */
final class CvText
{
    private const MOST = 60000;

    /** Null when the file is not a Word file that can be read. */
    public static function ofWord(string $path): ?string
    {
        if (! class_exists(ZipArchive::class)) {
            return null;
        }
        $zip = new ZipArchive;

        try {
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                return null;
            }
            $xml = $zip->getFromName('word/document.xml', 8 * 1024 * 1024);
            $zip->close();
        } catch (Throwable) {
            return null;
        }
        if (! is_string($xml) || $xml === '') {
            return null;
        }
        // A paragraph, a line break and a table cell each end a line. The rest of the markup is not text.
        $text = preg_replace(['~</w:p>|<w:br[^>]*/>|</w:tc>~', '~<w:tab[^>]*/>~', '~<[^>]+>~'], ["\n", ' ', ''], $xml);

        return html_entity_decode((string) $text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Tidy, of a size that can be kept, or null when there is nothing in it. */
    public static function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = preg_replace(['/[^\P{C}\n\t]+/u', '/[ \t]+/', "/ ?\n ?/", "/\n{3,}/"], ['', ' ', "\n", "\n\n"], $text) ?? '';
        $text = trim(mb_substr($text, 0, self::MOST));

        return $text === '' ? null : $text;
    }
}
