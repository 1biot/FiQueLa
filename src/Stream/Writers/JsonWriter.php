<?php

namespace FQL\Stream\Writers;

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

    public function close(): void
    {
        $data = $this->rows;
        if ($this->fileQuery->query !== null && $this->fileQuery->query !== '*') {
            $segments = array_values(array_filter(explode('.', $this->fileQuery->query), static fn (string $part) => $part !== '' && $part !== '*'));
            for ($i = count($segments) - 1; $i >= 0; $i--) {
                $data = [$segments[$i] => $data];
            }
        }

        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || $this->fileQuery->file === null) {
            return;
        }

        file_put_contents($this->fileQuery->file, $encoded . PHP_EOL);
    }

    public function getFileQuery(): FileQuery
    {
        return $this->fileQuery->query === null
            ? $this->fileQuery->withQuery('*')
            : $this->fileQuery;
    }
}
