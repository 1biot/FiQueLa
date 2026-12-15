<?php

namespace Results;

use FQL\Query\Provider;
use FQL\Results\InMemory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CSV, XLSX and ODS exports have a header with the columns of every row, not only of the
 * first one; text is written as text and a boolean as a boolean.
 */
class IntoColumnsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fql-into-columns-' . uniqid();
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $file) {
            unlink($this->dir . '/' . $file);
        }
        rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tabularFormats(): iterable
    {
        yield 'csv' => ['csv'];
        if (class_exists(\ZipArchive::class)) {
            yield 'xlsx' => ['xlsx'];
            yield 'ods' => ['ods'];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exportAndRead(string $format, array $rows): array
    {
        $target = sprintf('%s/out.%s', $this->dir, $format);
        (new InMemory($rows))->into(sprintf('%s(%s)', $format, $target));
        return iterator_to_array(Provider::fql(sprintf('SELECT * FROM %s(%s)', $format, $target))->execute(), false);
    }

    #[DataProvider('tabularFormats')]
    public function testAColumnOnlyLaterRowsHaveIsWritten(string $format): void
    {
        $rows = $this->exportAndRead($format, [
            ['id' => 1, 'name' => 'a'],
            ['id' => 2, 'name' => 'b', 'later' => 'x'],
            ['name' => 'c', 'id' => 3],
        ]);

        $this->assertSame(['id', 'name', 'later'], array_keys($rows[0]));
        // The CSV reader reads every value as text.
        $this->assertSame(['1', '2', '3'], array_map('strval', array_column($rows, 'id')));
        $this->assertSame(['a', 'b', 'c'], array_column($rows, 'name'));
        $this->assertSame('x', $rows[1]['later']);
        $this->assertContains($rows[0]['later'], [null, ''], 'a row without the column has an empty cell');
        $this->assertContains($rows[2]['later'], [null, '']);
    }

    #[DataProvider('tabularFormats')]
    public function testIntegerKeysAndColumnsOfLaterRowsKeepTheirOrder(string $format): void
    {
        $rows = $this->exportAndRead($format, [
            [0 => 'a', 1 => 'b'],
            [1 => 'd', 2 => 'e', 0 => 'c'],
        ]);

        $this->assertSame(['0', '1', '2'], array_map('strval', array_keys($rows[0])));
        $this->assertSame(['c', 'd', 'e'], array_values($rows[1]));
    }

    #[DataProvider('tabularFormats')]
    public function testTextStartingWithAnEqualsSignIsText(string $format): void
    {
        $formula = '=HYPERLINK("https://example.com","click")';
        $rows = $this->exportAndRead($format, [['id' => 1, 'note' => $formula], ['id' => 2, 'note' => '=1+1']]);

        $this->assertSame([$formula, '=1+1'], array_column($rows, 'note'));
        if ($format === 'xlsx') {
            // The XLSX reader gives the text of a formula too: the sheet must have no formula.
            $sheet = (string) file_get_contents(sprintf('zip://%s/out.xlsx#xl/worksheets/sheet1.xml', $this->dir));
            $this->assertStringContainsString('HYPERLINK', $sheet);
            $this->assertStringNotContainsString('<f>', $sheet);
        }
    }

    public function testXlsxBooleansReadBackAsBooleans(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ext-zip is needed for XLSX');
        }
        // ODS is written the same way, but OpenSpout 4.28 reads every ODS boolean as true.
        $rows = $this->exportAndRead('xlsx', [['id' => 1, 'ok' => true], ['id' => 2, 'ok' => false]]);

        $this->assertSame([true, false], array_column($rows, 'ok'));
    }

    public function testCsvWritesBooleansAsWords(): void
    {
        $target = $this->dir . '/out.csv';
        (new InMemory([['id' => 1, 'ok' => true], ['id' => 2, 'ok' => false, 'note' => null]]))
            ->into(sprintf('csv(%s)', $target));

        $this->assertSame("id,ok,note\n1,true,\n2,false,\n", file_get_contents($target));
    }

    #[DataProvider('tabularFormats')]
    public function testNoRowsGiveNoHeader(string $format): void
    {
        $target = sprintf('%s/empty.%s', $this->dir, $format);
        (new InMemory([]))->into(sprintf('%s(%s)', $format, $target));

        $this->assertFileExists($target);
        if ($format === 'csv') {
            $this->assertSame('', file_get_contents($target));
        }
    }

    public function testManyRowsAreWrittenInOrder(): void
    {
        $target = $this->dir . '/many.csv';
        $rows = [];
        for ($i = 1; $i <= 20000; $i++) {
            $rows[] = $i === 20000 ? ['id' => $i, 'text' => str_repeat('x', 100), 'last' => 'y'] : ['id' => $i, 'text' => str_repeat('x', 100)];
        }
        (new InMemory($rows))->into(sprintf('csv(%s)', $target));

        $lines = file($target, FILE_IGNORE_NEW_LINES) ?: [];
        $this->assertCount(20001, $lines);
        $this->assertSame('id,text,last', $lines[0]);
        $this->assertSame('1,' . str_repeat('x', 100) . ',', $lines[1]);
        $this->assertSame('20000,' . str_repeat('x', 100) . ',y', $lines[20000]);
    }
}
