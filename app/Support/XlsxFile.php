<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * An Excel file written a row at a time, so a year of attendance needs no more memory than a day.
 * Each sheet goes to a file of its own while it is written; save() puts them together.
 *
 * Text is always stored as text, never as a formula, whatever it starts with.
 */
final class XlsxFile
{
    private const FONTS = [
        'plain' => '<font><sz val="11"/><color rgb="FF25231F"/><name val="Calibri"/><family val="2"/></font>',
        'bold' => '<font><b/><sz val="11"/><color rgb="FF25231F"/><name val="Calibri"/><family val="2"/></font>',
        'head' => '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>',
        'title' => '<font><b/><sz val="16"/><color rgb="FF0E7C66"/><name val="Calibri"/><family val="2"/></font>',
        'muted' => '<font><sz val="10"/><color rgb="FF6B675F"/><name val="Calibri"/><family val="2"/></font>',
        'alert' => '<font><b/><sz val="11"/><color rgb="FFB42318"/><name val="Calibri"/><family val="2"/></font>',
        'card' => '<font><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/><family val="2"/></font>',
        'card_bold' => '<font><b/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/><family val="2"/></font>',
        'card_title' => '<font><b/><sz val="16"/><color rgb="FF000000"/><name val="Calibri"/><family val="2"/></font>',
        'card_red' => '<font><sz val="11"/><color rgb="FFC00000"/><name val="Calibri"/><family val="2"/></font>',
    ];

    private const FILLS = [
        'none' => '<fill><patternFill patternType="none"/></fill>',
        // Excel expects this one in second place.
        'gray125' => '<fill><patternFill patternType="gray125"/></fill>',
        'head' => 'FF0E7C66',
        'band' => 'FFF1EFE9',
        'worked' => 'FFDDF3E8',
        'leave' => 'FFDCE9FB',
        'holiday' => 'FFE9E1F7',
        'off' => 'FFEDEBE6',
        'absent' => 'FFFBDCD8',
        'open' => 'FFFDEFC8',
        'card' => 'FFD9E1F2',
    ];

    private const BORDERS = [
        'none' => '<border><left/><right/><top/><bottom/><diagonal/></border>',
        'under' => '<border><left/><right/><top/><bottom style="thin"><color rgb="FFD9D5CC"/></bottom><diagonal/></border>',
        'over' => '<border><left/><right/><top style="thin"><color rgb="FF25231F"/></top><bottom/><diagonal/></border>',
        'box' => '<border><left style="thin"><color rgb="FFFFFFFF"/></left><right style="thin"><color rgb="FFFFFFFF"/></right><top style="thin"><color rgb="FFFFFFFF"/></top><bottom style="thin"><color rgb="FFFFFFFF"/></bottom><diagonal/></border>',
        'line' => '<border><left style="thin"><color rgb="FF000000"/></left><right style="thin"><color rgb="FF000000"/></right><top style="thin"><color rgb="FF000000"/></top><bottom style="thin"><color rgb="FF000000"/></bottom><diagonal/></border>',
    ];

    private const FORMATS = [
        'general' => 0,
        'whole' => 1,
        'hours' => 164,
        'short' => 165,
        'signed' => 166,
        'money' => 167,
        'money0' => 168,
        'money3' => 169,
        'clock' => 170,
    ];

    /**
     * What a cell can look like: font, fill, border, number format, and how it is aligned.
     * A sheet names one of these for a cell or a whole row.
     */
    private const STYLES = [
        'plain' => ['plain', 'none', 'none', 'general', ''],
        'bold' => ['bold', 'none', 'none', 'general', ''],
        'title' => ['title', 'none', 'none', 'general', ''],
        'muted' => ['muted', 'none', 'none', 'general', ''],
        'note' => ['muted', 'none', 'none', 'general', 'vertical="top" wrapText="1"'],
        'wrap' => ['plain', 'none', 'none', 'general', 'vertical="top" wrapText="1"'],
        'head' => ['head', 'head', 'none', 'general', 'vertical="center" wrapText="1"'],
        'label' => ['bold', 'band', 'none', 'general', ''],
        'hours' => ['plain', 'none', 'none', 'hours', ''],
        'signed' => ['plain', 'none', 'none', 'signed', ''],
        'whole' => ['plain', 'none', 'none', 'whole', ''],
        // By how many decimals the currency has.
        'money' => ['plain', 'none', 'none', 'money', ''],
        'money0' => ['plain', 'none', 'none', 'money0', ''],
        'money3' => ['plain', 'none', 'none', 'money3', ''],
        'alert' => ['alert', 'none', 'none', 'general', ''],
        'total' => ['bold', 'band', 'over', 'general', ''],
        'total_hours' => ['bold', 'band', 'over', 'hours', ''],
        'total_signed' => ['bold', 'band', 'over', 'signed', ''],
        'total_money' => ['bold', 'band', 'over', 'money', ''],
        'total_money0' => ['bold', 'band', 'over', 'money0', ''],
        'total_money3' => ['bold', 'band', 'over', 'money3', ''],
        'grid_head' => ['head', 'head', 'box', 'general', 'horizontal="center" vertical="center" wrapText="1"'],
        'grid_worked' => ['plain', 'worked', 'box', 'short', 'horizontal="center"'],
        'grid_leave' => ['plain', 'leave', 'box', 'general', 'horizontal="center"'],
        'grid_holiday' => ['plain', 'holiday', 'box', 'general', 'horizontal="center"'],
        'grid_off' => ['muted', 'off', 'box', 'general', 'horizontal="center"'],
        'grid_absent' => ['alert', 'absent', 'box', 'general', 'horizontal="center"'],
        'grid_open' => ['plain', 'open', 'box', 'general', 'horizontal="center"'],
        'grid_empty' => ['plain', 'none', 'box', 'general', 'horizontal="center"'],
        // The time card, which looks like the one of BioTime. A time is a part of a day, as Excel has it.
        'card' => ['card', 'none', 'line', 'general', ''],
        'card_title' => ['card_title', 'none', 'line', 'general', 'horizontal="center" vertical="center"'],
        'card_head' => ['card_bold', 'card', 'line', 'general', 'vertical="center"'],
        'card_center' => ['card', 'none', 'line', 'general', 'horizontal="center"'],
        'card_red' => ['card_red', 'none', 'line', 'general', ''],
        'card_off' => ['card_red', 'none', 'line', 'general', 'horizontal="center"'],
        'card_clock' => ['card', 'none', 'line', 'clock', 'horizontal="left"'],
        'card_number' => ['card', 'none', 'line', 'short', 'horizontal="left"'],
        'card_absent' => ['card_red', 'none', 'line', 'short', 'horizontal="left"'],
    ];

    /** @var list<XlsxSheet> */
    private array $sheets = [];

    private bool $saved = false;

    public function __construct(private readonly string $title = '') {}

    /**
     * A new sheet, after the ones made before it.
     *
     * @param  list<int|float>  $widths  of the columns from A on, in characters
     * @param  int  $frozenRows  rows that stay in view when the sheet is scrolled
     */
    public function sheet(string $name, array $widths = [], int $frozenRows = 0, int $frozenColumns = 0): XlsxSheet
    {
        return $this->sheets[] = new XlsxSheet($name, count($this->sheets) + 1, $widths, $frozenRows, $frozenColumns);
    }

    public static function style(?string $name): int
    {
        static $places = null;
        $places ??= array_flip(array_keys(self::STYLES));

        return $name === null ? 0 : $places[$name];
    }

    /**
     * The finished file. It is the caller's to delete.
     */
    public function save(): string
    {
        if ($this->saved || $this->sheets === []) {
            throw new RuntimeException('This file has no sheets, or was saved before.');
        }
        $this->saved = true;
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;

        try {
            if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The file could not be written.');
            }
            $zip->addFromString('[Content_Types].xml', $this->contentTypes());
            $zip->addFromString('_rels/.rels', $this->relations([
                ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument', 'xl/workbook.xml'],
                ['http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml'],
            ]));
            $zip->addFromString('docProps/core.xml', $this->properties());
            $zip->addFromString('xl/workbook.xml', $this->workbook());
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->relations([
                ...array_map(fn (XlsxSheet $sheet) => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet', 'worksheets/sheet'.$sheet->number.'.xml'], $this->sheets),
                ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles', 'styles.xml'],
            ]));
            $zip->addFromString('xl/styles.xml', $this->styles());
            foreach ($this->sheets as $sheet) {
                $zip->addFile($sheet->finish(), 'xl/worksheets/sheet'.$sheet->number.'.xml');
            }
            // The sheets are read here, so they can go only after it.
            if (! $zip->close()) {
                throw new RuntimeException('The file could not be written.');
            }

            return $path;
        } catch (\Throwable $error) {
            if (is_string($path) && is_file($path)) {
                unlink($path);
            }

            throw $error;
        } finally {
            $this->discard();
        }
    }

    /** Forget what was written so far. Safe to call twice. */
    public function discard(): void
    {
        foreach ($this->sheets as $sheet) {
            $sheet->discard();
        }
    }

    public static function text(string $value): string
    {
        $value = mb_substr(mb_scrub($value, 'UTF-8'), 0, 32000);

        // Characters XML cannot hold would make the whole file unreadable.
        return htmlspecialchars((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** `A`, `B`, … `AA` for 1, 2, … 27. */
    public static function column(int $number): string
    {
        $letters = '';
        while ($number > 0) {
            $letters = chr(65 + ($number - 1) % 26).$letters;
            $number = intdiv($number - 1, 26);
        }

        return $letters;
    }

    private function contentTypes(): string
    {
        $sheets = implode('', array_map(fn (XlsxSheet $sheet) => '<Override PartName="/xl/worksheets/sheet'.$sheet->number.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>', $this->sheets));

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .$sheets
            .'</Types>';
    }

    /** @param  list<array{0: string, 1: string}>  $targets */
    private function relations(array $targets): string
    {
        $items = '';
        foreach ($targets as $index => [$type, $target]) {
            $items .= '<Relationship Id="rId'.($index + 1).'" Type="'.$type.'" Target="'.$target.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$items.'</Relationships>';
    }

    private function properties(): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:title>'.self::text($this->title).'</dc:title><dc:creator>SmackChat</dc:creator>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">'.$now.'</dcterms:modified>'
            .'</cp:coreProperties>';
    }

    private function workbook(): string
    {
        $sheets = '';
        $names = '';
        foreach ($this->sheets as $index => $sheet) {
            $sheets .= '<sheet name="'.self::text($sheet->name).'" sheetId="'.$sheet->number.'" r:id="rId'.($index + 1).'"/>';
            if ($sheet->filtered() !== null) {
                // Excel looks for the filter's range under this name.
                $names .= '<definedName name="_xlnm._FilterDatabase" localSheetId="'.$index.'" hidden="1">\''.str_replace("'", "''", self::text($sheet->name)).'\'!'.$sheet->filtered().'</definedName>';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<bookViews><workbookView activeTab="0"/></bookViews>'
            .'<sheets>'.$sheets.'</sheets>'
            .($names === '' ? '' : '<definedNames>'.$names.'</definedNames>')
            .'</workbook>';
    }

    private function styles(): string
    {
        $fills = '';
        foreach (self::FILLS as $fill) {
            $fills .= str_starts_with($fill, '<') ? $fill : '<fill><patternFill patternType="solid"><fgColor rgb="'.$fill.'"/><bgColor indexed="64"/></patternFill></fill>';
        }

        $cells = '';
        foreach (self::STYLES as [$font, $fill, $border, $format, $alignment]) {
            $cells .= '<xf numFmtId="'.self::FORMATS[$format].'" fontId="'.$this->place(self::FONTS, $font).'" fillId="'.$this->place(self::FILLS, $fill).'" borderId="'.$this->place(self::BORDERS, $border).'" xfId="0"'
                .' applyFont="1" applyFill="1" applyBorder="1" applyNumberFormat="1"'
                .($alignment === '' ? '/>' : ' applyAlignment="1"><alignment '.$alignment.'/></xf>');
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="7"><numFmt numFmtId="164" formatCode="0.00"/><numFmt numFmtId="165" formatCode="0.0"/><numFmt numFmtId="166" formatCode="0.00;[Red]\-0.00"/><numFmt numFmtId="167" formatCode="#,##0.00;[Red]\-#,##0.00"/><numFmt numFmtId="168" formatCode="#,##0;[Red]\-#,##0"/><numFmt numFmtId="169" formatCode="#,##0.000;[Red]\-#,##0.000"/><numFmt numFmtId="170" formatCode="hh:mm"/></numFmts>'
            .'<fonts count="'.count(self::FONTS).'">'.implode('', self::FONTS).'</fonts>'
            .'<fills count="'.count(self::FILLS).'">'.$fills.'</fills>'
            .'<borders count="'.count(self::BORDERS).'">'.implode('', self::BORDERS).'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.count(self::STYLES).'">'.$cells.'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    /** @param  array<string, mixed>  $list */
    private function place(array $list, string $name): int
    {
        return array_search($name, array_keys($list), true);
    }
}
