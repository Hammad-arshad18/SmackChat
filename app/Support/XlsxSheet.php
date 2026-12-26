<?php

namespace App\Support;

use RuntimeException;

/** One sheet of an XlsxFile. Rows are written as they come and cannot be changed afterwards. */
final class XlsxSheet
{
    /** @var resource|null */
    private $file;

    private string $path;

    private int $rows = 0;

    /** @var list<string> */
    private array $merged = [];

    private ?string $filter = null;

    /**
     * @param  list<int|float>  $widths
     */
    public function __construct(
        public readonly string $name,
        public readonly int $number,
        array $widths,
        int $frozenRows,
        int $frozenColumns,
    ) {
        $path = tempnam(sys_get_temp_dir(), 'sheet');
        $file = $path === false ? false : fopen($path, 'wb');
        if ($file === false) {
            throw new RuntimeException('The sheet could not be written.');
        }
        $this->path = $path;
        $this->file = $file;

        $columns = '';
        foreach (array_values($widths) as $index => $width) {
            $columns .= '<col min="'.($index + 1).'" max="'.($index + 1).'" width="'.$width.'" customWidth="1"/>';
        }

        fwrite($this->file, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            // Printed on its side and as wide as the page, like the screen shows it.
            .'<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            .'<sheetViews><sheetView workbookViewId="0"'.($number === 1 ? ' tabSelected="1"' : '').'>'.$this->pane($frozenRows, $frozenColumns).'</sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="15"/>'
            .($columns === '' ? '' : '<cols>'.$columns.'</cols>')
            .'<sheetData>');
    }

    /**
     * The next row. A number is stored as a number and everything else as text.
     *
     * @param  list<int|float|string|null>  $values
     * @param  string|list<?string>|null  $styles  one for the row, or one for each cell
     * @return int the row's number
     */
    public function row(array $values, string|array|null $styles = null, ?float $height = null): int
    {
        $number = ++$this->rows;
        $cells = '';
        foreach (array_values($values) as $index => $value) {
            $style = XlsxFile::style(is_array($styles) ? ($styles[$index] ?? null) : $styles);
            $at = ' r="'.XlsxFile::column($index + 1).$number.'"'.($style ? ' s="'.$style.'"' : '');

            if ($value === null || $value === '' || (is_float($value) && ! is_finite($value))) {
                // An empty cell is written only for what it looks like.
                $cells .= $style ? '<c'.$at.'/>' : '';
            } elseif (is_int($value) || is_float($value)) {
                $cells .= '<c'.$at.'><v>'.$value.'</v></c>';
            } else {
                $cells .= '<c'.$at.' t="inlineStr"><is><t xml:space="preserve">'.XlsxFile::text((string) $value).'</t></is></c>';
            }
        }

        fwrite($this->file, '<row r="'.$number.'"'.($height ? ' ht="'.$height.'" customHeight="1"' : '').'>'.$cells.'</row>');

        return $number;
    }

    /** An empty row. */
    public function gap(): int
    {
        return ++$this->rows;
    }

    /** The row written last, or 0. */
    public function last(): int
    {
        return $this->rows;
    }

    /** Join the cells of one row from one column to another. */
    public function merge(int $row, int $from, int $to): void
    {
        $this->merged[] = XlsxFile::column($from).$row.':'.XlsxFile::column($to).$row;
    }

    /** Give the table under a heading row Excel's filter arrows. Call it once the last row is written. */
    public function filter(int $headingRow, int $columns): void
    {
        if ($this->rows > $headingRow) {
            $this->filter = 'A'.$headingRow.':'.XlsxFile::column($columns).$this->rows;
        }
    }

    /** `$A$1:$N$20`, for the workbook's list of names. */
    public function filtered(): ?string
    {
        return $this->filter === null ? null : (string) preg_replace('/([A-Z]+)(\d+)/', '\$$1\$$2', $this->filter);
    }

    /** Close the sheet and say where it is. */
    public function finish(): string
    {
        if ($this->file !== null) {
            $merges = '';
            foreach ($this->merged as $range) {
                $merges .= '<mergeCell ref="'.$range.'"/>';
            }
            fwrite($this->file, '</sheetData>'
                .($this->filter === null ? '' : '<autoFilter ref="'.$this->filter.'"/>')
                .($merges === '' ? '' : '<mergeCells count="'.count($this->merged).'">'.$merges.'</mergeCells>')
                .'<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
                .'<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
                .'</worksheet>');
            fclose($this->file);
            $this->file = null;
        }

        return $this->path;
    }

    public function discard(): void
    {
        if ($this->file !== null) {
            fclose($this->file);
            $this->file = null;
        }
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function pane(int $rows, int $columns): string
    {
        if ($rows === 0 && $columns === 0) {
            return '';
        }
        $corner = XlsxFile::column($columns + 1).($rows + 1);
        $active = match (true) {
            $rows > 0 && $columns > 0 => 'bottomRight',
            $rows > 0 => 'bottomLeft',
            default => 'topRight',
        };

        return '<pane'.($columns ? ' xSplit="'.$columns.'"' : '').($rows ? ' ySplit="'.$rows.'"' : '').' topLeftCell="'.$corner.'" activePane="'.$active.'" state="frozen"/>'
            .'<selection pane="'.$active.'" activeCell="'.$corner.'" sqref="'.$corner.'"/>';
    }
}
