<?php

namespace Stream;

use FQL\Exception\UnexpectedValueException;
use FQL\Interface\Writer;
use FQL\Query\FileQuery;
use FQL\Stream\Writers\OdsWriter;
use FQL\Stream\Writers\XlsxWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A value the XLSX and ODS writers cannot write as it is throws: OpenSpout would write
 * an empty cell (text that is not UTF-8) or a boolean (a nested value whose JSON fails).
 */
class SpreadsheetWriterValuesTest extends TestCase
{
    private string $target;

    protected function setUp(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ext-zip is needed for XLSX and ODS');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->target)) {
            @unlink($this->target);
        }
    }

    /**
     * @return iterable<string, array{string, class-string<Writer>, array<string, mixed>, string}>
     */
    public static function rowsThatCannotBeWritten(): iterable
    {
        foreach (['xlsx' => XlsxWriter::class, 'ods' => OdsWriter::class] as $format => $class) {
            yield "$format, nested value without JSON" => [$format, $class, ['id' => 2, 'tags' => [INF]], '"tags"'];
            yield "$format, text not UTF-8" => [$format, $class, ['id' => 2, 'tags' => "Caf\xE9"], '"tags"'];
        }
    }

    /**
     * @param class-string<Writer> $class
     * @param array<string, mixed> $row
     */
    #[DataProvider('rowsThatCannotBeWritten')]
    public function testARowThatCannotBeWrittenThrows(string $format, string $class, array $row, string $column): void
    {
        $this->target = sys_get_temp_dir() . '/fql-sheet-' . uniqid() . '.' . $format;
        $writer = new $class(new FileQuery(sprintf('%s(%s)', $format, $this->target)));
        $writer->write(['id' => 1, 'tags' => 'ok']);
        try {
            $writer->write($row);
            $this->fail('Expected UnexpectedValueException');
        } catch (UnexpectedValueException $e) {
            $this->assertStringContainsString('row 2', $e->getMessage());
            $this->assertStringContainsString($column, $e->getMessage());
        } finally {
            $writer->close();
        }
    }

    /**
     * @param class-string<Writer> $class
     */
    #[DataProvider('formats')]
    public function testAColumnNameThatIsNotUtf8Throws(string $format, string $class): void
    {
        $this->target = sys_get_temp_dir() . '/fql-sheet-' . uniqid() . '.' . $format;
        $writer = new $class(new FileQuery(sprintf('%s(%s)', $format, $this->target)));
        try {
            $this->expectException(UnexpectedValueException::class);
            $writer->write(["Caf\xE9" => 1]);
        } finally {
            $writer->close();
        }
    }

    /**
     * @return iterable<string, array{string, class-string<Writer>}>
     */
    public static function formats(): iterable
    {
        yield 'xlsx' => ['xlsx', XlsxWriter::class];
        yield 'ods' => ['ods', OdsWriter::class];
    }
}
