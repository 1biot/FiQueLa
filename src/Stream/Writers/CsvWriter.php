<?php

namespace FQL\Stream\Writers;

use FQL\Exception;
use FQL\Interface\Writer;
use FQL\Query\FileQuery;

/**
 * Native CSV writer built on top of `fopen` + `fputcsv` — deliberately
 * dependency-free so the hot-path row emission stays as close to bare-metal
 * PHP as possible. Encoding, delimiter, enclosure and BOM emission are all
 * controlled via FileQuery parameters.
 *
 * Rows are formatted into memory and written to the file with `fwrite()` in parts of
 * about 64 KB and the rest on {@see close()}. A part not written whole, as on a full
 * disk, throws {@see Exception\UnableOpenFileException}, and so does every later write
 * and the close (the file is incomplete); {@see close()} closes the file either way. A
 * nested value that cannot be written as JSON throws
 * {@see Exception\UnexpectedValueException}.
 */
class CsvWriter implements Writer
{
    /** Bytes of CSV collected before they are written to the file. */
    private const WRITE_SIZE = 65536;

    /** @var resource|null the file, until {@see close()} */
    private $handle;

    /** @var resource rows formatted and not written to the file yet */
    private $buffer;

    /** Why an earlier write failed; every later write fails too. */
    private ?string $failure = null;

    private int $rows = 0;

    private readonly string $delimiter;
    private readonly string $enclosure;
    private readonly ?string $targetEncoding;
    private readonly bool $emitBom;

    /** @var string[]|null */
    private ?array $headers = null;

    /**
     * @throws Exception\UnableOpenFileException
     */
    public function __construct(private readonly FileQuery $fileQuery)
    {
        $this->delimiter = $this->readSingleChar('delimiter', ',');
        $this->enclosure = $this->readSingleChar('enclosure', '"');

        $encoding = $this->fileQuery->getParam('encoding');
        $this->targetEncoding = (is_string($encoding) && $encoding !== '' && strcasecmp($encoding, 'UTF-8') !== 0)
            ? $encoding
            : null;

        $bomFlag = $this->fileQuery->getParam('bom');
        $this->emitBom = $bomFlag !== null && !in_array(
            is_string($bomFlag) ? strtolower($bomFlag) : $bomFlag,
            ['0', 'false', 'off', 'no', false, 0],
            true
        );

        $target = $this->fileQuery->file ?? 'php://memory';
        $handle = @fopen($target, 'w');
        if ($handle === false) {
            throw new Exception\UnableOpenFileException(
                sprintf('Unable to open CSV target "%s" for writing.', $target)
            );
        }
        $this->handle = $handle;
        $this->buffer = fopen('php://memory', 'w+') ?: throw new Exception\UnableOpenFileException(
            'Unable to open a memory buffer for the CSV rows.'
        );

        if ($this->emitBom && $this->targetEncoding === null) {
            // UTF-8 BOM — opt-in only; prior library behaviour did not emit one.
            fwrite($this->buffer, "\xEF\xBB\xBF");
        }
    }

    /**
     * @param array<int|string, mixed> $row
     * @throws Exception\UnexpectedValueException when a nested value cannot be written as JSON
     * @throws Exception\UnableOpenFileException when the CSV is not written to the file whole
     */
    public function write(array $row): void
    {
        if ($this->handle === null) {
            throw new Exception\UnableOpenFileException(
                sprintf('Cannot write CSV to "%s": the writer is closed.', $this->file())
            );
        }
        if ($this->failure !== null) {
            throw new Exception\UnableOpenFileException($this->failure);
        }
        $this->rows++;

        $ordered = [];
        foreach ($this->headers ?? array_map('strval', array_keys($row)) as $header) {
            $value = $row[$header] ?? null;
            if (is_scalar($value) || $value === null) {
                $ordered[] = $value;
                continue;
            }
            $json = json_encode($value, JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                throw new Exception\UnexpectedValueException(sprintf(
                    'Cannot write row %d as CSV: the value of "%s" cannot be written as JSON: %s',
                    $this->rows,
                    $header,
                    json_last_error_msg()
                ));
            }
            $ordered[] = $json;
        }

        $headers = $this->headers;
        if ($headers === null) {
            // An integer key (a CSV read with useHeader: "0") is the header "0", "1", …
            $headers = array_map('strval', array_keys($row));
            $this->headers = $headers;
            $this->writeRow($headers);
        }

        $this->writeRow($ordered);
        if (ftell($this->buffer) >= self::WRITE_SIZE) {
            $this->writeBuffer(sprintf('at row %d', $this->rows));
        }
    }

    /**
     * Writes the rest and closes the file; the file is closed also when the rest cannot
     * be written. A second call does nothing.
     *
     * @throws Exception\UnableOpenFileException when the rest is not written whole
     */
    public function close(): void
    {
        $handle = $this->handle;
        if ($handle === null) {
            return;
        }
        try {
            $this->writeBuffer('at the end of the file');
        } finally {
            fclose($handle);
            fclose($this->buffer);
            $this->handle = null;
        }
    }

    public function getFileQuery(): FileQuery
    {
        return $this->fileQuery->query === null
            ? $this->fileQuery->withQuery('*')
            : $this->fileQuery;
    }

    /**
     * Serialises a row with `fputcsv` after an optional UTF-8 → target
     * encoding conversion per cell. Per-cell iconv sounds expensive but it
     * runs only over the cells the caller actually emits (write-side volume
     * is typically orders of magnitude smaller than read-side), and avoids
     * layering a `php://filter` wrapper on the file pointer that's hard to
     * reason about for consumers.
     *
     * @param array<int, string|int|float|bool|null> $cells
     * @throws Exception\UnableOpenFileException
     */
    private function writeRow(array $cells): void
    {
        if ($this->targetEncoding !== null) {
            foreach ($cells as $idx => $cell) {
                if (!is_string($cell)) {
                    continue;
                }
                $converted = @iconv('UTF-8', $this->targetEncoding, $cell);
                if ($converted === false) {
                    throw new Exception\UnableOpenFileException(
                        sprintf(
                            'Unable to transcode CSV cell from UTF-8 to "%s".',
                            $this->targetEncoding
                        )
                    );
                }
                $cells[$idx] = $converted;
            }
        }

        if (fputcsv($this->buffer, $cells, $this->delimiter, $this->enclosure, '') === false) {
            throw new Exception\UnableOpenFileException('Failed to write CSV row.');
        }
    }

    /**
     * Writes the rows collected so far to the file, whole, or throws.
     *
     * @param string $where where in the file the rows end, for the message
     * @throws Exception\UnableOpenFileException
     */
    private function writeBuffer(string $where): void
    {
        if ($this->failure !== null) {
            throw new Exception\UnableOpenFileException($this->failure);
        }
        $csv = (string) stream_get_contents($this->buffer, -1, 0);
        ftruncate($this->buffer, 0);
        rewind($this->buffer);
        if ($csv !== '' && $this->handle !== null && @fwrite($this->handle, $csv) !== strlen($csv)) {
            $this->failure = sprintf(
                'Failed to write CSV to "%s" %s; the file is incomplete.',
                $this->file(),
                $where
            );
            throw new Exception\UnableOpenFileException($this->failure);
        }
    }

    private function file(): string
    {
        return $this->fileQuery->file ?? 'php://memory';
    }

    /**
     * Reads a single-character FileQuery parameter, defaulting to `$default`
     * if the value is missing or empty. Values longer than a single byte
     * are truncated — delimiter / enclosure are by convention one byte in
     * standard CSV dialects.
     */
    private function readSingleChar(string $name, string $default): string
    {
        $value = $this->fileQuery->getParam($name);
        if (!is_string($value) || $value === '') {
            return $default;
        }
        return $value[0];
    }
}
