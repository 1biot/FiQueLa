<?php

namespace FQL\Interface;

use FQL\Query\FileQuery;

interface Writer
{
    /**
     * Write a single row. A column with an integer key (a CSV read with
     * `useHeader: "0"`) is named by the key as text: `0`, `1`, …
     *
     * @param array<int|string, mixed> $row
     */
    public function write(array $row): void;

    /**
     * Finalize and close the file.
     */
    public function close(): void;

    /**
     * Returns effective FileQuery with default query applied (for reading back the written file).
     */
    public function getFileQuery(): FileQuery;
}
