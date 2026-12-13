<?php

namespace Stream;

use FQL\Exception\UnableOpenFileException;
use FQL\Exception\UnexpectedValueException;
use FQL\Query\FileQuery;
use FQL\Stream\Writers\NdJsonWriter;
use PHPUnit\Framework\TestCase;

/**
 * A row the NDJSON writer cannot write whole is an error, never a row left out.
 */
class NdJsonWriterTest extends TestCase
{
    private const SCHEME = 'fql-short-write';

    protected function setUp(): void
    {
        stream_wrapper_register(self::SCHEME, ShortWriteStream::class);
        ShortWriteStream::$written = '';
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::SCHEME);
    }

    public function testARowThatIsNotValidJsonThrows(): void
    {
        $file = sys_get_temp_dir() . '/fql-ndjson-' . uniqid() . '.ndjson';
        $writer = new NdJsonWriter(new FileQuery(sprintf('ndjson(%s)', $file)));
        try {
            $writer->write(['id' => 1]);
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('Cannot write row 2 as JSON: Malformed UTF-8');
            $writer->write(['id' => "\xFF"]);
        } finally {
            $writer->close();
            @unlink($file);
        }
    }

    public function testARowWrittenInPartThrows(): void
    {
        // Room for the first line only: {"id":1}\n is 9 bytes.
        ShortWriteStream::$capacity = 12;
        $writer = new NdJsonWriter(new FileQuery(sprintf('ndjson("%s://out.ndjson")', self::SCHEME)));
        $writer->write(['id' => 1]);
        try {
            $writer->write(['id' => 2]);
            $this->fail('Expected UnableOpenFileException');
        } catch (UnableOpenFileException $e) {
            $this->assertStringContainsString('row 2', $e->getMessage());
        } finally {
            $writer->close();
        }
        $this->assertStringStartsWith("{\"id\":1}\n", ShortWriteStream::$written);
    }

    public function testAFileThatCannotBeOpenedThrows(): void
    {
        $this->expectException(UnableOpenFileException::class);
        new NdJsonWriter(new FileQuery(sprintf('ndjson(%s/missing-folder/out.ndjson)', sys_get_temp_dir())));
    }
}

/** @internal A stream that takes only so many bytes. */
final class ShortWriteStream
{
    public static int $capacity = 0;
    public static string $written = '';

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $room = max(0, self::$capacity - strlen(self::$written));
        $taken = substr($data, 0, $room);
        self::$written .= $taken;
        return strlen($taken);
    }

    public function stream_close(): void
    {
    }
}
