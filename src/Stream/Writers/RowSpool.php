<?php

namespace FQL\Stream\Writers;

use FQL\Exception\UnableOpenFileException;

/**
 * The rows of a CSV or spreadsheet export, kept until the writer closes, so that its
 * header has the columns of every row – in the order they first appear – and not only
 * those of the first row. A row without a column has an empty cell in it.
 *
 * The rows are kept as serialized lists of cells in a `php://temp` stream: in memory up
 * to 2 MB, then in a temporary file.
 *
 * @internal
 */
final class RowSpool
{
    /** Bytes of rows kept in memory before the stream moves them to a temporary file. */
    private const MEMORY = 2 * 1024 * 1024;

    /** @var array<int|string, int> column name => its position in the header */
    private array $positions = [];

    /** @var resource|null */
    private $stream;

    private int $count = 0;

    /**
     * @throws UnableOpenFileException
     */
    public function __construct()
    {
        $stream = fopen(sprintf('php://temp/maxmemory:%d', self::MEMORY), 'w+b');
        if ($stream === false) {
            throw new UnableOpenFileException('Unable to open a temporary stream for the rows of the export.');
        }
        $this->stream = $stream;
    }

    /**
     * Keeps a row. `$cell` turns each value into the cell to write; it gets the value, the
     * name of its column and whether this row is the first with that column.
     *
     * @param array<int|string, mixed> $row
     * @param callable(mixed, string, bool): (string|int|float|bool|null) $cell
     * @throws UnableOpenFileException when the row cannot be kept (a full disk)
     */
    public function add(array $row, callable $cell): void
    {
        $stream = $this->open();
        $cells = [];
        foreach ($row as $key => $value) {
            $position = $this->positions[$key] ?? null;
            $new = $position === null;
            if ($new) {
                $position = count($this->positions);
            }
            // An integer key (a CSV read with useHeader: "0") is the column "0", "1", …
            $cells[$position] = $cell($value, (string) $key, $new);
            if ($new) {
                $this->positions[$key] = $position;
            }
        }
        $this->count++;

        $data = serialize($cells);
        $frame = pack('N', strlen($data)) . $data;
        if (@fwrite($stream, $frame) !== strlen($frame)) {
            throw new UnableOpenFileException(sprintf(
                'Unable to keep row %d of the export in a temporary file; the disk may be full.',
                $this->count
            ));
        }
    }

    public function count(): int
    {
        return $this->count;
    }

    /**
     * The columns of every row kept, in the order they first appeared.
     *
     * @return string[]
     */
    public function headers(): array
    {
        return array_map('strval', array_keys($this->positions));
    }

    /**
     * The rows kept, in order, each with a cell for every column of {@see headers()}.
     *
     * @return \Generator<int, array<int, string|int|float|bool|null>>
     * @throws UnableOpenFileException when the rows cannot be read back
     */
    public function rows(): \Generator
    {
        $stream = $this->open();
        $columns = count($this->positions);
        rewind($stream);
        for ($row = 1; $row <= $this->count; $row++) {
            $length = fread($stream, 4);
            $unpacked = $length !== false && strlen($length) === 4 ? unpack('N', $length) : false;
            $data = is_array($unpacked) && $unpacked[1] > 0 ? fread($stream, $unpacked[1]) : false;
            $cells = $data !== false && is_array($unpacked) && strlen($data) === $unpacked[1]
                ? unserialize($data, ['allowed_classes' => false])
                : false;
            if (!is_array($cells)) {
                throw new UnableOpenFileException(
                    sprintf('Unable to read row %d of the export back from its temporary file.', $row)
                );
            }
            $ordered = [];
            for ($position = 0; $position < $columns; $position++) {
                $ordered[] = $cells[$position] ?? null;
            }
            yield $ordered;
        }
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return resource
     * @throws UnableOpenFileException
     */
    private function open()
    {
        return $this->stream ?? throw new UnableOpenFileException('The rows of the export were already written.');
    }
}
