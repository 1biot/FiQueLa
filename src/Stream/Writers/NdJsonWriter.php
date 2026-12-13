<?php

namespace FQL\Stream\Writers;

use FQL\Exception;
use FQL\Interface\Writer;
use FQL\Query\FileQuery;

/**
 * One JSON object per line, written as the rows come. A row that cannot be encoded or
 * written whole throws, so that the export fails instead of leaving the row out.
 */
class NdJsonWriter implements Writer
{
    /** @var resource|null */
    private $handle = null;
    private int $rows = 0;

    /**
     * @throws Exception\UnableOpenFileException
     */
    public function __construct(private readonly FileQuery $fileQuery)
    {
        if ($this->fileQuery->file === null) {
            return;
        }
        $handle = @fopen($this->fileQuery->file, 'wb');
        if ($handle === false) {
            throw new Exception\UnableOpenFileException(
                sprintf('Unable to open NDJSON target "%s" for writing.', $this->fileQuery->file)
            );
        }
        $this->handle = $handle;
    }

    /**
     * @param array<int|string, mixed> $row
     * @throws Exception\UnexpectedValueException when the row cannot be encoded as JSON
     * @throws Exception\UnableOpenFileException when the row is not written whole
     */
    public function write(array $row): void
    {
        if ($this->handle === null) {
            return;
        }
        $this->rows++;

        // A row is a JSON object even when its keys are 0, 1, … (json_encode()
        // would write such an array as a JSON array).
        $json = json_encode(
            $row !== [] && array_is_list($row) ? (object) $row : $row,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($json === false) {
            throw new Exception\UnexpectedValueException(
                sprintf('Cannot write row %d as JSON: %s', $this->rows, json_last_error_msg())
            );
        }

        $line = $json . PHP_EOL;
        if (@fwrite($this->handle, $line) !== strlen($line)) {
            throw new Exception\UnableOpenFileException(
                sprintf('Failed to write NDJSON row %d to "%s".', $this->rows, (string) $this->fileQuery->file)
            );
        }
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function getFileQuery(): FileQuery
    {
        return $this->fileQuery->query === null
            ? $this->fileQuery->withQuery('*')
            : $this->fileQuery;
    }
}
