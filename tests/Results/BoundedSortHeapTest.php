<?php

namespace Results;

use FQL\Enum\Sort;
use FQL\Results\BoundedSortHeap;
use PHPUnit\Framework\TestCase;

class BoundedSortHeapTest extends TestCase
{
    public function testKeepsTopNSmallestAscending(): void
    {
        // score => id : 5=>1, 1=>2, 3=>3, 2=>4, 4=>5
        $heap = new BoundedSortHeap([Sort::ASC], 3);
        foreach ([[5, 1], [1, 2], [3, 3], [2, 4], [4, 5]] as [$score, $id]) {
            $heap->offer([$score], ['id' => $id]);
        }

        // Three smallest scores (1, 2, 3) in ascending order => ids 2, 4, 3.
        $this->assertSame(
            [['id' => 2], ['id' => 4], ['id' => 3]],
            $heap->sorted()
        );
    }

    public function testKeepsTopNLargestDescending(): void
    {
        $heap = new BoundedSortHeap([Sort::DESC], 3);
        foreach ([[5, 1], [1, 2], [3, 3], [2, 4], [4, 5]] as [$score, $id]) {
            $heap->offer([$score], ['id' => $id]);
        }

        // Three largest scores (5, 4, 3) in descending order => ids 1, 5, 3.
        $this->assertSame(
            [['id' => 1], ['id' => 5], ['id' => 3]],
            $heap->sorted()
        );
    }

    public function testMultiKeyOrdering(): void
    {
        // ORDER BY group ASC, score DESC
        $heap = new BoundedSortHeap([Sort::ASC, Sort::DESC], 4);
        $rows = [
            ['keys' => [1, 10], 'id' => 'a'],
            ['keys' => [2, 50], 'id' => 'b'],
            ['keys' => [1, 30], 'id' => 'c'],
            ['keys' => [2, 20], 'id' => 'd'],
            ['keys' => [1, 20], 'id' => 'e'],
        ];
        foreach ($rows as $row) {
            $heap->offer($row['keys'], ['id' => $row['id']]);
        }

        // group 1 (score desc): c(30), e(20), a(10); group 2 (score desc): b(50), d(20)
        // Top 4 keeps the four that sort first: c, e, a, b
        $this->assertSame(
            [['id' => 'c'], ['id' => 'e'], ['id' => 'a'], ['id' => 'b']],
            $heap->sorted()
        );
    }

    public function testStableTieBreakKeepsInsertionOrder(): void
    {
        // All keys equal: the earliest-inserted rows must survive, in order.
        $heap = new BoundedSortHeap([Sort::ASC], 3);
        foreach (range(1, 5) as $id) {
            $heap->offer([0], ['id' => $id]);
        }

        $this->assertSame(
            [['id' => 1], ['id' => 2], ['id' => 3]],
            $heap->sorted()
        );
    }

    public function testCapacityLargerThanInputReturnsEverythingSorted(): void
    {
        $heap = new BoundedSortHeap([Sort::ASC], 100);
        foreach ([[3, 1], [1, 2], [2, 3]] as [$score, $id]) {
            $heap->offer([$score], ['id' => $id]);
        }

        $this->assertSame(
            [['id' => 2], ['id' => 3], ['id' => 1]],
            $heap->sorted()
        );
    }

    public function testZeroCapacityRetainsNothing(): void
    {
        $heap = new BoundedSortHeap([Sort::ASC], 0);
        $heap->offer([1], ['id' => 1]);
        $heap->offer([2], ['id' => 2]);

        $this->assertSame([], $heap->sorted());
    }

    public function testEmptyInputReturnsEmpty(): void
    {
        $heap = new BoundedSortHeap([Sort::ASC], 5);

        $this->assertSame([], $heap->sorted());
    }

    public function testSupportsMixedScalarKeyTypes(): void
    {
        $heap = new BoundedSortHeap([Sort::ASC], 3);
        foreach ([['banana', 1], ['apple', 2], ['cherry', 3], ['avocado', 4]] as [$name, $id]) {
            $heap->offer([$name], ['id' => $id]);
        }

        // Alphabetical: apple, avocado, banana => ids 2, 4, 1
        $this->assertSame(
            [['id' => 2], ['id' => 4], ['id' => 1]],
            $heap->sorted()
        );
    }

    /**
     * Cross-checks the heap against a stable usort + slice reference across
     * randomized inputs, directions, and capacities. PHP's usort is stable, so
     * ties keep insertion order — exactly the heap's tie-break contract.
     *
     * @dataProvider randomizedScenarios
     * @param array<int, Sort> $directions
     */
    public function testMatchesStableSortAndSliceReference(array $directions, int $capacity, int $seed): void
    {
        mt_srand($seed);

        /** @var list<array{keys: array<int, int>, item: array{id: int}}> $rows */
        $rows = [];
        $count = mt_rand(0, 60);
        for ($id = 0; $id < $count; $id++) {
            $keys = [];
            foreach ($directions as $_) {
                $keys[] = mt_rand(0, 5); // small range => lots of ties
            }
            $rows[] = ['keys' => $keys, 'item' => ['id' => $id]];
        }

        $heap = new BoundedSortHeap($directions, $capacity);
        foreach ($rows as $row) {
            $heap->offer($row['keys'], $row['item']);
        }

        $expected = $this->referenceTopN($rows, $directions, $capacity);

        $this->assertSame($expected, $heap->sorted());
    }

    /**
     * @return array<string, array{0: array<int, Sort>, 1: int, 2: int}>
     */
    public static function randomizedScenarios(): array
    {
        $scenarios = [];
        foreach ([[Sort::ASC], [Sort::DESC], [Sort::ASC, Sort::DESC], [Sort::DESC, Sort::ASC]] as $d => $directions) {
            foreach ([0, 1, 5, 10, 1000] as $capacity) {
                foreach ([1, 42, 7777] as $seed) {
                    $label = sprintf('dirs#%d cap=%d seed=%d', $d, $capacity, $seed);
                    $scenarios[$label] = [$directions, $capacity, $seed];
                }
            }
        }

        return $scenarios;
    }

    public function testDrainYieldsTheRowsInOrderAndEmptiesTheHeap(): void
    {
        $heap = new BoundedSortHeap([Sort::ASC], 3);
        foreach ([[5, 1], [1, 2], [3, 3], [2, 4], [4, 5]] as [$score, $id]) {
            $heap->offer([$score], ['id' => $id]);
        }

        $this->assertSame([['id' => 2], ['id' => 4], ['id' => 3]], iterator_to_array($heap->drain(), false));
        $this->assertCount(0, $heap);
    }

    public function testTiesKeepTheRowsThatCameFirst(): void
    {
        // A candidate equal to the worst kept row is rejected, so the earlier rows stay.
        $heap = new BoundedSortHeap([Sort::DESC], 2);
        foreach ([[7, 'a'], [7, 'b'], [7, 'c'], [9, 'd'], [7, 'e']] as [$score, $id]) {
            $heap->offer([$score], ['id' => $id]);
        }

        $this->assertSame([['id' => 'd'], ['id' => 'a']], $heap->sorted());
    }

    /**
     * Above 1000 kept rows the heap holds them serialized; what comes out must be
     * exactly what went in.
     */
    public function testLargeCapacityRestoresRowsExactly(): void
    {
        mt_srand(42);
        $rows = [];
        for ($i = 0; $i < 4000; $i++) {
            $item = [
                'id' => $i,
                'float' => $i % 3 === 0 ? 0.1 + 0.2 : $i / 7,
                'null' => null,
                'bool' => $i % 2 === 0,
                '7' => 'int-like key',
                'nested' => ['tags' => ['x', 'y'], 'deep' => ['n' => $i]],
                'text' => str_repeat('ř', $i % 5),
            ];
            $rows[] = ['keys' => [mt_rand(0, 300), mt_rand(0, 3)], 'item' => $item];
        }

        $directions = [Sort::DESC, Sort::ASC];
        $heap = new BoundedSortHeap($directions, 1500);
        foreach ($rows as $row) {
            $heap->offer($row['keys'], $row['item']);
        }

        $this->assertSame(
            $this->referenceTopN($rows, $directions, 1500),
            iterator_to_array($heap->drain(), false)
        );
    }

    /**
     * drain($skip) yields what a full drain yields after its first $skip rows.
     * Only the yielded rows are extracted: the skipped ones stay in the heap.
     * Up to 1000 kept rows stay arrays, above that they are serialized; 2000 is
     * more than the 1500 rows offered.
     */
    public function testDrainWithSkipYieldsTheRowsAfterTheSkippedOnes(): void
    {
        foreach ([[Sort::ASC], [Sort::DESC], [Sort::DESC, Sort::ASC]] as $d => $directions) {
            foreach ([10, 1000, 1001, 2000] as $capacity) {
                mt_srand($capacity * 31 + $d);
                $rows = [];
                for ($id = 0; $id < 1500; $id++) {
                    $keys = [];
                    foreach ($directions as $_) {
                        $keys[] = mt_rand(0, 50); // lots of ties
                    }
                    $rows[] = ['keys' => $keys, 'item' => ['id' => $id, 'nested' => ['n' => $id / 4]]];
                }
                $sorted = $this->referenceTopN($rows, $directions, $capacity);
                $kept = count($sorted);
                $filled = new BoundedSortHeap($directions, $capacity);
                foreach ($rows as $row) {
                    $filled->offer($row['keys'], $row['item']);
                }

                foreach ([0, 1, intdiv($kept, 2), $kept - 1, $kept, $kept + 7] as $skip) {
                    $label = sprintf('dirs#%d cap=%d skip=%d', $d, $capacity, $skip);
                    $heap = clone $filled;

                    $this->assertSame(
                        array_slice($sorted, max(0, $skip)),
                        iterator_to_array($heap->drain($skip), false),
                        $label
                    );
                    $this->assertCount(min($skip, $kept), $heap, $label);
                }
            }
        }
    }

    public function testDrainedRowsOutliveTheHeap(): void
    {
        $heap = new BoundedSortHeap([Sort::ASC], 1500);
        for ($id = 0; $id < 2000; $id++) {
            $heap->offer([($id * 7) % 2000], ['id' => $id]);
        }

        $rows = $heap->drain(1490);
        $reference = \WeakReference::create($heap);
        unset($heap);

        // The generator does not hold the heap, so the skipped rows are freed already.
        $this->assertNull($reference->get());
        $this->assertSame(
            [1490, 1491, 1492, 1493, 1494, 1495, 1496, 1497, 1498, 1499],
            array_map(static fn (array $row): int => ($row['id'] * 7) % 2000, iterator_to_array($rows, false))
        );
    }

    public function testNegativeSkipSkipsNothing(): void
    {
        $heap = new BoundedSortHeap([Sort::DESC], 3);
        foreach ([4, 9, 1, 7] as $score) {
            $heap->offer([$score], ['score' => $score]);
        }

        $this->assertSame([['score' => 9], ['score' => 7], ['score' => 4]], iterator_to_array($heap->drain(-2), false));
        $this->assertCount(0, $heap);
    }

    /**
     * Stable reference: full sort by the same key/direction rules, then take the
     * first $capacity rows.
     *
     * @param list<array{keys: array<int, int>, item: array{id: int}}> $rows
     * @param array<int, Sort> $directions
     * @return list<array{id: int}>
     */
    private function referenceTopN(array $rows, array $directions, int $capacity): array
    {
        usort($rows, static function (array $a, array $b) use ($directions): int {
            foreach ($directions as $i => $direction) {
                $cmp = $direction === Sort::ASC
                    ? ($a['keys'][$i] <=> $b['keys'][$i])
                    : ($b['keys'][$i] <=> $a['keys'][$i]);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return 0; // stable: keep insertion order on full tie
        });

        return array_map(
            static fn (array $row): array => $row['item'],
            array_slice($rows, 0, $capacity)
        );
    }
}
