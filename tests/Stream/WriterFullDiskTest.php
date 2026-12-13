<?php

namespace Stream;

use FQL\Exception\UnableOpenFileException;
use FQL\Interface\Writer;
use FQL\Query\FileQuery;
use FQL\Stream\Writers\CsvWriter;
use FQL\Stream\Writers\JsonWriter;
use FQL\Stream\Writers\NdJsonWriter;
use FQL\Stream\Writers\OdsWriter;
use FQL\Stream\Writers\XlsxWriter;
use FQL\Stream\Writers\XmlWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A writer whose file cannot take the data (a full disk) throws, never leaves a file that
 * looks written. /dev/full (Linux) fails every write as a full disk does.
 */
class WriterFullDiskTest extends TestCase
{
    /**
     * @return iterable<string, array{string, class-string<Writer>}>
     */
    public static function writers(): iterable
    {
        yield 'csv' => ['csv', CsvWriter::class];
        yield 'json' => ['json', JsonWriter::class];
        yield 'ndjson' => ['ndjson', NdJsonWriter::class];
        yield 'xml' => ['xml', XmlWriter::class];
        yield 'xlsx' => ['xlsx', XlsxWriter::class];
        yield 'ods' => ['ods', OdsWriter::class];
    }

    /**
     * @param class-string<Writer> $class
     */
    #[DataProvider('writers')]
    public function testAWriteToAFullDiskThrows(string $format, string $class): void
    {
        if (!is_writable('/dev/full')) {
            $this->markTestSkipped('/dev/full exists on Linux only');
        }

        // The writer itself: WriterFactory refuses a file that exists.
        $writer = new $class(new FileQuery(sprintf('%s(/dev/full)', $format)));
        // fputcsv() and OpenSpout report the failed write as a notice too; the test is
        // about the exception.
        set_error_handler(static fn (int $level, string $message): bool => str_contains($message, 'errno=28'));
        $this->expectException(UnableOpenFileException::class);
        try {
            for ($id = 1; $id <= 2000; $id++) {
                $writer->write(['id' => $id, 'text' => str_repeat('x', 100)]);
            }
        } finally {
            try {
                $writer->close();
            } finally {
                restore_error_handler();
            }
        }
    }
}
