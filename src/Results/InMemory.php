<?php

namespace FQL\Results;

use FQL\Exception;
use FQL\Interface\Aggregable;

/**
 * @phpstan-import-type StreamProviderArrayIteratorValue from Stream
*/
class InMemory extends ResultsProvider implements Aggregable
{
    /**
     * Bytes of serialized rows a collected result keeps in memory before its
     * temporary stream moves to a file in the system temp directory.
     */
    private const BUFFER_MEMORY = 8 * 1024 * 1024;

    /** Serialized rows are written to, and read from, the temporary stream in chunks of this size. */
    private const CHUNK = 65536;

    /**
     * Rows passed to the constructor.
     * @var \ArrayIterator<int, StreamProviderArrayIteratorValue>|null
     */
    private ?\ArrayIterator $data = null;

    /** Rows collected by {@see fromRows()}, serialized one after another. */
    private ?\SplTempFileObject $buffer = null;

    /**
     * Byte length of every row in {@see $buffer}, in order.
     * @var list<int>
     */
    private array $lengths = [];

    /**
     * @param array<int, StreamProviderArrayIteratorValue> $results
    */
    public function __construct(array $results)
    {
        $this->data = new \ArrayIterator($results);
    }

    /**
     * Collects the rows of a query result. They are kept serialized in a
     * temporary stream — in memory up to {@see self::BUFFER_MEMORY}, on disk
     * past it — and restored one at a time on every iteration, so a large
     * result costs a fraction of the memory its rows would take as arrays.
     * The keys of `$rows` are dropped.
     *
     * @internal
     * @param iterable<StreamProviderArrayIteratorValue> $rows
     * @throws Exception\UnexpectedValueException
     */
    public static function fromRows(iterable $rows): self
    {
        $result = new self([]);
        $result->data = null;

        $buffer = new \SplTempFileObject(self::BUFFER_MEMORY);
        $pending = '';
        foreach ($rows as $row) {
            $payload = serialize($row);
            $result->lengths[] = strlen($payload);
            // Writes are batched: once the buffer lives on disk, a write per row
            // would cost a system call per row.
            $pending .= $payload;
            if (strlen($pending) >= self::CHUNK) {
                self::write($buffer, $pending);
                $pending = '';
            }
        }
        self::write($buffer, $pending);
        $result->buffer = $buffer;

        return $result;
    }

    /**
     * @return \Traversable<int, StreamProviderArrayIteratorValue>
     * @throws Exception\UnexpectedValueException
     */
    public function getIterator(): \Traversable
    {
        if ($this->buffer !== null) {
            return $this->read($this->buffer);
        }

        return $this->data ?? new \ArrayIterator([]);
    }

    public function count(): int
    {
        return $this->buffer !== null ? count($this->lengths) : ($this->data?->count() ?? 0);
    }

    /**
     * A serialized result carries its rows, not the temporary stream.
     *
     * @return array{results: list<StreamProviderArrayIteratorValue>}
     * @throws Exception\UnexpectedValueException
     */
    public function __serialize(): array
    {
        return ['results' => iterator_to_array($this->getIterator(), false)];
    }

    /**
     * @param array{results: list<StreamProviderArrayIteratorValue>} $data
     */
    public function __unserialize(array $data): void
    {
        $this->data = new \ArrayIterator($data['results']);
    }

    /**
     * Reads the rows back in order, a chunk at a time. Every iteration keeps its
     * own position, so two iterations can run side by side.
     *
     * @return \Generator<int, StreamProviderArrayIteratorValue>
     * @throws Exception\UnexpectedValueException
     */
    private function read(\SplTempFileObject $buffer): \Generator
    {
        $position = 0;
        $chunk = '';
        $offset = 0;
        foreach ($this->lengths as $length) {
            while (strlen($chunk) - $offset < $length) {
                $buffer->fseek($position);
                $read = $buffer->fread(max(self::CHUNK, $length));
                if ($read === false || $read === '') {
                    throw new Exception\UnexpectedValueException('unable to read a collected row back');
                }
                $position += strlen($read);
                $chunk = substr($chunk, $offset) . $read;
                $offset = 0;
            }

            $row = unserialize(substr($chunk, $offset, $length), ['allowed_classes' => false]);
            if (!is_array($row)) {
                throw new Exception\UnexpectedValueException('unable to restore a collected row');
            }
            $offset += $length;
            yield $row;
        }
    }

    /**
     * @throws Exception\UnexpectedValueException
     */
    private static function write(\SplTempFileObject $buffer, string $data): void
    {
        if ($data !== '' && $buffer->fwrite($data) !== strlen($data)) {
            throw new Exception\UnexpectedValueException('unable to write rows to the temporary stream');
        }
    }
}
