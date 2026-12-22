<?php

namespace Stream;

use FQL\Exception\FileNotFoundException;
use FQL\Stream\Xls;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\TestCase;

class XlsTest extends TestCase
{
    private string $xlsxFile;

    protected function setUp(): void
    {
        $baseName = sys_get_temp_dir() . '/fiquela-xls-' . uniqid();
        $this->xlsxFile = $baseName . '.xlsx';

        $this->createSpreadsheet($this->xlsxFile);
    }

    protected function tearDown(): void
    {
        if (file_exists($this->xlsxFile)) {
            unlink($this->xlsxFile);
        }
    }

    public function testOpen(): void
    {
        $xlsx = Xls::open($this->xlsxFile);

        $this->assertInstanceOf(Xls::class, $xlsx);
    }

    public function testOpenFileNotExisted(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessage('File not found or not readable.');

        Xls::open('/path/to/file/not/existed.xlsx');
    }

    public function testReadFromSheetAndStartCell(): void
    {
        $stream = Xls::open($this->xlsxFile);
        $data = iterator_to_array($stream->getStream('Sheet1.G14'));

        $this->assertSame(
            [
                ['Name' => 'Product A', 'Price' => 10],
                ['Name' => 'Product B', 'Price' => 20],
            ],
            $data
        );
    }

    public function testReadBySheetIndex(): void
    {
        $stream = Xls::open($this->xlsxFile);
        $data = iterator_to_array($stream->getStream('2'));

        $this->assertSame(
            [
                ['Other' => 'Value1'],
            ],
            $data
        );
    }

    public function testReadBySheetIndexWithCell(): void
    {
        $stream = Xls::open($this->xlsxFile);
        $data = iterator_to_array($stream->getStream('1.G14'));

        $this->assertSame(
            [
                ['Name' => 'Product A', 'Price' => 10],
                ['Name' => 'Product B', 'Price' => 20],
            ],
            $data
        );
    }

    public function testReadDefaultSheet(): void
    {
        $stream = Xls::open($this->xlsxFile);
        $data = iterator_to_array($stream->getStream(null));

        // Default sheet is Sheet1, starting at A1 — columns A-F are empty,
        // so reading from A1 will find no headers until G14
        // Actually, reading from A1 will get an empty header row → empty result
        // The first row (row 1) is entirely empty, so the generator should return nothing
        $this->assertSame([], $data);
    }

    public function testSheetNotFound(): void
    {
        $stream = Xls::open($this->xlsxFile);

        $this->expectException(\FQL\Exception\UnableOpenFileException::class);
        $this->expectExceptionMessage('Sheet "NonExistent" not found.');
        iterator_to_array($stream->getStream('NonExistent'));
    }

    public function testStopAtEmptyRow(): void
    {
        // Create a file with a gap (empty row) in data
        $file = sys_get_temp_dir() . '/fiquela-xls-gap-' . uniqid() . '.xlsx';
        $writer = new Writer();
        $writer->openToFile($file);

        // Sheet 1: header + 2 data rows + empty row + more data
        $writer->addRow(new Row([Cell::fromValue('Col1'), Cell::fromValue('Col2')]));
        $writer->addRow(new Row([Cell::fromValue('a'), Cell::fromValue('b')]));
        $writer->addRow(new Row([Cell::fromValue('c'), Cell::fromValue('d')]));
        // Empty row — openspout skips empty rows by default, so write a row of empty strings
        $writer->addRow(new Row([Cell::fromValue(''), Cell::fromValue('')]));
        $writer->addRow(new Row([Cell::fromValue('e'), Cell::fromValue('f')]));

        $writer->close();

        try {
            $stream = Xls::open($file);
            $data = iterator_to_array($stream->getStream(null));

            // Should stop at the empty row, returning only 2 data rows
            $this->assertSame(
                [
                    ['Col1' => 'a', 'Col2' => 'b'],
                    ['Col1' => 'c', 'Col2' => 'd'],
                ],
                $data
            );
        } finally {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function testRepeatedHeaderNamesKeepEveryColumn(): void
    {
        $path = sys_get_temp_dir() . '/fiquela-xls-dup-' . uniqid() . '.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(new Row([Cell::fromValue('id'), Cell::fromValue('name'), Cell::fromValue('name')]));
        $writer->addRow(new Row([Cell::fromValue(1), Cell::fromValue('Alice'), Cell::fromValue('Smith')]));
        $writer->close();

        try {
            $rows = iterator_to_array(Xls::open($path)->getStreamGenerator(null), false);
            $this->assertSame(['id', 'name', 'name_2'], array_keys($rows[0]));
            $this->assertSame(['Alice', 'Smith'], [$rows[0]['name'], $rows[0]['name_2']]);
        } finally {
            unlink($path);
        }
    }

    private function createSpreadsheet(string $path): void
    {
        $writer = new Writer();
        $writer->openToFile($path);

        // Sheet1: data at G14:H16 (need to pad rows/columns)
        $sheet1 = $writer->getCurrentSheet();
        $sheet1->setName('Sheet1');

        // Rows 1-13: empty rows (13 rows of padding)
        for ($r = 1; $r <= 13; $r++) {
            $writer->addRow(new Row([Cell::fromValue('')]));
        }

        // Row 14: 6 empty cells (A-F) + Name + Price in columns G and H
        $writer->addRow(new Row([
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue('Name'),
            Cell::fromValue('Price'),
        ]));

        // Row 15: 6 empty cells + Product A + 10
        $writer->addRow(new Row([
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue('Product A'),
            Cell::fromValue(10),
        ]));

        // Row 16: 6 empty cells + Product B + 20
        $writer->addRow(new Row([
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue(''),
            Cell::fromValue('Product B'),
            Cell::fromValue(20),
        ]));

        // Sheet2: simple data
        $newSheet = $writer->addNewSheetAndMakeItCurrent();
        $newSheet->setName('Sheet2');
        $writer->addRow(new Row([Cell::fromValue('Other')]));
        $writer->addRow(new Row([Cell::fromValue('Value1')]));

        $writer->close();
    }
}
