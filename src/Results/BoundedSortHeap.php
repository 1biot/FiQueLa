<?php

namespace FQL\Results;

use FQL\Enum;

/**
 * Fixed-capacity max-heap used for Top-N sorting (`ORDER BY ... LIMIT`).
 *
 * Rows are ordered by their pre-evaluated ORDER BY sort keys. The row that
 * would sort *last* sits at the root, so once the heap is full a better row
 * evicts the current worst one in O(log n), and a row that would sort after
 * the root is rejected in O(1) without entering the heap — capping memory at
 * the configured capacity regardless of how many rows are offered. Ties are
 * broken by insertion order, so the drained result is identical to the stable
 * {@see usort()} path used for unbounded sorts.
 *
 * Every entry is a small packed list — the sort key (the bare value for a
 * single ORDER BY key, a list for more), the insertion sequence and the row.
 * A heap that may hold more than {@see self::SERIALIZE_ABOVE} rows keeps each
 * row serialized to a string: keys stay native, so comparisons never
 * unserialize; a row is serialized only when it enters the heap and
 * unserialized only when it is drained. A smaller heap keeps the arrays, its
 * memory is negligible and serializing would only slow down an input that
 * keeps replacing rows.
 *
 * @phpstan-import-type StreamProviderArrayIteratorValue from Stream
 * @phpstan-type HeapEntry array{0: mixed, 1: int, 2: string|StreamProviderArrayIteratorValue}
 * @extends \SplHeap<HeapEntry>
 */
final class BoundedSortHeap extends \SplHeap
{
    private const SERIALIZE_ABOVE = 1000;

    private int $seq = 0;

    private readonly bool $singleKey;

    private readonly bool $serialize;

    /**
     * @param array<int, Enum\Sort> $directions Sort direction per ORDER BY key.
     * @param int $capacity Maximum number of rows to retain (`offset + limit`).
     */
    public function __construct(
        private readonly array $directions,
        private readonly int $capacity,
    ) {
        $this->singleKey = count($directions) === 1;
        $this->serialize = $capacity > self::SERIALIZE_ABOVE;
    }

    /**
     * Offers a row to the heap, evicting the worst retained row when full.
     *
     * @param array<int, mixed> $keys Pre-evaluated ORDER BY key values.
     * @param StreamProviderArrayIteratorValue $item
     */
    public function offer(array $keys, array $item): void
    {
        $entry = [$this->singleKey ? $keys[0] : $keys, $this->seq++];
        if (count($this) >= $this->capacity) {
            // Full: a row that sorts after the current worst one (a tie
            // included, the later row loses) would be evicted right away.
            if ($this->capacity <= 0 || $this->compare($entry, $this->top()) > 0) {
                return;
            }
            $this->extract();
        }

        $entry[] = $this->serialize ? serialize($item) : $item;
        $this->insert($entry);
    }

    /**
     * Removes the retained rows that come after the first $skip and yields
     * them in ascending ORDER BY order, unserializing one row at a time.
     *
     * The heap gives the row that sorts last first, so the rows after the
     * first $skip are the first `count - $skip` extracted: only they are
     * extracted and unserialized. The $skip rows that sort first stay in the
     * heap and are freed with it. Without $skip this consumes the heap.
     *
     * The rows are extracted when drain() is called, and the generator it
     * returns does not hold the heap, so dropping the heap frees the skipped
     * rows at once.
     *
     * @return \Generator<int, StreamProviderArrayIteratorValue>
     */
    public function drain(int $skip = 0): \Generator
    {
        $entries = [];
        for ($n = count($this) - max(0, $skip); $n > 0; $n--) {
            $entries[] = $this->extract();
        }

        return self::restore($entries);
    }

    /**
     * Yields the rows of extracted entries (the row that sorts last first) in
     * ascending ORDER BY order.
     *
     * @param list<HeapEntry> $entries
     * @return \Generator<int, StreamProviderArrayIteratorValue>
     */
    private static function restore(array $entries): \Generator
    {
        for ($i = count($entries) - 1; $i >= 0; $i--) {
            $row = $entries[$i][2];
            unset($entries[$i]);
            if (is_string($row)) {
                /** @var StreamProviderArrayIteratorValue $row */
                $row = unserialize($row, ['allowed_classes' => false]);
            }
            yield $row;
        }
    }

    /**
     * Returns the retained rows in ascending ORDER BY order. This consumes the heap.
     *
     * @return list<StreamProviderArrayIteratorValue>
     */
    public function sorted(): array
    {
        return iterator_to_array($this->drain(), false);
    }

    /**
     * @param array{0: mixed, 1: int} $value1
     * @param array{0: mixed, 1: int} $value2
     */
    protected function compare(mixed $value1, mixed $value2): int
    {
        if ($this->singleKey) {
            $cmp = $this->directions[0] === Enum\Sort::ASC
                ? ($value1[0] <=> $value2[0])
                : ($value2[0] <=> $value1[0]);
        } else {
            $cmp = 0;
            foreach ($this->directions as $i => $direction) {
                $cmp = $direction === Enum\Sort::ASC
                    ? ($value1[0][$i] <=> $value2[0][$i])
                    : ($value2[0][$i] <=> $value1[0][$i]);
                if ($cmp !== 0) {
                    break;
                }
            }
        }

        // Positive => $value1 sorts after $value2, so it carries the higher
        // extraction priority and is the first to be evicted. Stable tie-break:
        // a later row sorts "after" an earlier one.
        return $cmp !== 0 ? $cmp : $value1[1] <=> $value2[1];
    }
}
