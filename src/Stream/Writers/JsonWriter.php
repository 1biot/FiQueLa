<?php

namespace FQL\Stream\Writers;

use FQL\Exception;
use FQL\Interface\Writer;
use FQL\Query\FileQuery;

class JsonWriter implements Writer
{
    /** @var list<array<int|string, mixed>|object> */
    private array $rows = [];

    public function __construct(private readonly FileQuery $fileQuery)
    {
    }

    /**
     * @param array<int|string, mixed> $row
     */
    public function write(array $row): void
    {
        // A row is a JSON object even when its keys are 0, 1, … (json_encode()
        // would write such an array as a JSON array).
        $this->rows[] = $row !== [] && array_is_list($row) ? (object) $row : $row;
    }

    /**
     * Writes every row at once: the format has no end until the last row.
     *
     * @throws Exception\UnexpectedValueException when the rows cannot be encoded as JSON
     * @throws Exception\UnableOpenFileException when the file is not written whole
     */
    public function close(): void
    {
        $data = $this->rows;
        if ($this->fileQuery->query !== null && $this->fileQuery->query !== '*') {
            $segments = array_values(array_filter(explode('.', $this->fileQuery->query), static fn (string $part) => $part !== '' && $part !== '*'));
            for ($i = count($segments) - 1; $i >= 0; $i--) {
                $data = [$segments[$i] => $data];
            }
        }

        if ($this->fileQuery->file === null) {
            return;
        }
        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new Exception\UnexpectedValueException(
                sprintf('Cannot write the rows as JSON: %s', json_last_error_msg())
            );
        }

        $content = $encoded . PHP_EOL;
        if (@file_put_contents($this->fileQuery->file, $content) !== strlen($content)) {
            throw new Exception\UnableOpenFileException(
                sprintf('Failed to write JSON to "%s".', $this->fileQuery->file)
            );
        }
    }

    public function getFileQuery(): FileQuery
    {
        return $this->fileQuery->query === null
            ? $this->fileQuery->withQuery('*')
            : $this->fileQuery;
    }
}
