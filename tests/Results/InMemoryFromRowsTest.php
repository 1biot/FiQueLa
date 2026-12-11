<?php

namespace Results;

use FQL\Results\InMemory;
use PHPUnit\Framework\TestCase;

class InMemoryFromRowsTest extends TestCase
{
    /**
     * @return list<array<int|string, mixed>>
     */
    private function rows(): array
    {
        return [
            ['id' => 1, 'name' => 'Žluťoučký kůň', 'price' => 0.1 + 0.2, 'tags' => ['a', 'b']],
            ['id' => 2, 'name' => null, 'price' => -5, 'nested' => ['deep' => ['x' => true]]],
            ['id' => 3, '7' => 'int-like key', 'price' => '12.50', 'empty' => []],
            ['id' => 4, 'price' => PHP_INT_MAX, 'text' => "multi\nline \"quoted\""],
        ];
    }

    /**
     * @return \Generator<int, array<int|string, mixed>>
     */
    private function generate(): \Generator
    {
        // Keys repeat, as they do across UNION branches: they must not matter.
        foreach ($this->rows() as $row) {
            yield 0 => $row;
        }
    }

    public function testRestoresTheRowsExactlyAndInOrder(): void
    {
        $result = InMemory::fromRows($this->generate());

        $this->assertSame($this->rows(), iterator_to_array($result, false));
        $this->assertCount(4, $result);
    }

    public function testCanBeReadAgainAndSideBySide(): void
    {
        $result = InMemory::fromRows($this->rows());

        $pairs = [];
        foreach ($result as $outer) {
            foreach ($result as $inner) {
                $pairs[] = $outer['id'] . '-' . $inner['id'];
            }
        }

        $this->assertCount(16, $pairs);
        $this->assertSame('1-1', $pairs[0]);
        $this->assertSame('4-4', $pairs[15]);
        $this->assertSame($this->rows(), iterator_to_array($result, false));
    }

    public function testAnswersLikeAResultBuiltFromAnArray(): void
    {
        $collected = InMemory::fromRows($this->rows());
        $plain = new InMemory($this->rows());

        $this->assertSame($plain->count(), $collected->count());
        $this->assertSame($plain->sum('price'), $collected->sum('price'));
        $this->assertSame($plain->avg('price'), $collected->avg('price'));
        $this->assertSame($plain->min('price'), $collected->min('price'));
        $this->assertSame($plain->max('price'), $collected->max('price'));
        $this->assertSame($plain->fetch(), $collected->fetch());
        $this->assertSame($plain->fetchSingle('name'), $collected->fetchSingle('name'));
        $this->assertSame(
            iterator_to_array($plain->fetchNth('even'), false),
            iterator_to_array($collected->fetchNth('even'), false)
        );
        $this->assertTrue($collected->exists());
    }

    public function testEmptyResult(): void
    {
        $result = InMemory::fromRows([]);

        $this->assertCount(0, $result);
        $this->assertSame([], iterator_to_array($result, false));
        $this->assertFalse($result->exists());
    }

    public function testRowsLargerThanTheMemoryBufferGoToDiskAndComeBack(): void
    {
        // 12 rows of 1 MB: past the 8 MB kept in memory, so the buffer moves to a file.
        $rows = [];
        for ($i = 0; $i < 12; $i++) {
            $rows[] = ['id' => $i, 'blob' => str_repeat(chr(65 + $i), 1024 * 1024)];
        }
        $rows[] = ['id' => 12, 'blob' => ''];

        $result = InMemory::fromRows($rows);

        $this->assertCount(13, $result);
        // Row by row: PHPUnit 10 exports both sides of every assertion, also a
        // passing one, and two 12 MB arrays would take most of the suite's memory.
        for ($pass = 0; $pass < 2; $pass++) {
            $seen = 0;
            foreach ($result as $row) {
                $this->assertTrue($row === $rows[$seen], sprintf('row %d, pass %d', $seen, $pass));
                $seen++;
            }
            $this->assertSame(13, $seen);
        }
    }

    public function testSerializedResultKeepsItsRows(): void
    {
        $result = InMemory::fromRows($this->rows());

        $copy = unserialize(serialize($result));

        $this->assertInstanceOf(InMemory::class, $copy);
        $this->assertSame($this->rows(), iterator_to_array($copy, false));
        $this->assertCount(4, $copy);
    }
}
