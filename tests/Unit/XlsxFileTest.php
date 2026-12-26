<?php

namespace Tests\Unit;

use App\Support\XlsxFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/** The Excel files the exports are written with. */
class XlsxFileTest extends TestCase
{
    public function test_a_file_is_read_back_as_it_was_written(): void
    {
        $file = new XlsxFile('Hours & <days>');
        $first = $file->sheet('People', [20, 10, 10], 1, 1);
        $first->row(['Name', 'Hours', 'Days'], 'head');
        $first->row(['Amal', 7.5, 3], [null, 'hours', 'whole']);
        $first->row(['Bilal', null, 0]);
        $first->filter(1, 3);
        $second = $file->sheet("Bilal's");
        $title = $second->row(['Across']);
        $second->merge($title, 1, 4);
        $second->gap();
        $second->row([null, 'third row']);

        $book = $this->open($file);

        $this->assertSame(['People', "Bilal's"], $book->getSheetNames());
        $this->assertSame('Hours & <days>', $book->getProperties()->getTitle());
        $people = $book->getSheetByName('People');
        $this->assertSame([['Name', 'Hours', 'Days'], ['Amal', 7.5, 3], ['Bilal', null, 0]], $people->toArray(null, false, false));
        $this->assertSame('A1:C3', $people->getAutoFilter()->getRange());
        $this->assertSame('B2', $people->getFreezePane());
        $this->assertSame('0.00', $people->getStyle('B2')->getNumberFormat()->getFormatCode());
        $this->assertTrue($people->getStyle('A1')->getFont()->getBold());
        $this->assertSame(['A1:D1' => 'A1:D1'], $book->getSheetByName("Bilal's")->getMergeCells());
        $this->assertSame([['Across', null], [null, null], [null, 'third row']], $book->getSheetByName("Bilal's")->toArray(null, false, false));
    }

    public function test_what_people_wrote_stays_text(): void
    {
        $file = new XlsxFile;
        $sheet = $file->sheet('Names');
        // A name can start like a formula, and can hold what XML cannot.
        $sheet->row(['=HYPERLINK("http://example.test")', "Tab\tand \x01bell\x0B", '+1 & <more>', '007', "two\nlines 😀"]);

        $cells = $this->open($file)->getSheetByName('Names');

        $this->assertSame(DataType::TYPE_INLINE, $cells->getCell('A1')->getDataType());
        $this->assertSame(
            [['=HYPERLINK("http://example.test")', "Tab\tand bell", '+1 & <more>', '007', "two\nlines 😀"]],
            $cells->toArray(null, false, false),
        );
    }

    public function test_columns_are_named_past_z(): void
    {
        $this->assertSame(['A', 'Z', 'AA', 'AZ', 'BA', 'ZZ', 'AAA'], array_map(XlsxFile::column(...), [1, 26, 27, 52, 53, 702, 703]));
    }

    public function test_nothing_is_left_behind(): void
    {
        $before = glob(sys_get_temp_dir().'/sheet*');
        $file = new XlsxFile;
        $file->sheet('One')->row(['x']);
        $file->sheet('Two')->row(['y']);
        unlink($file->save());

        $unfinished = new XlsxFile;
        $unfinished->sheet('One')->row(['x']);
        $unfinished->discard();

        $this->assertSame($before, glob(sys_get_temp_dir().'/sheet*'));
    }

    private function open(XlsxFile $file): Spreadsheet
    {
        $path = $file->save();

        try {
            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }
}
