<?php

namespace Results;

use FQL\Sql\Provider as SqlProvider;
use PHPUnit\Framework\TestCase;

/**
 * EXPLAIN ANALYZE reports in `mem_peak_kb` how much each phase raised the
 * query's memory peak, in KiB, measured from the memory in use when the query
 * started: neither the host process's earlier peak nor memory the caller holds
 * counts. Allocator details differ between PHP versions, so the tests assert
 * ranges and orderings, not exact numbers.
 */
class ExplainMemoryTest extends TestCase
{
    private const ROWS = 3000;
    private const BIG_BYTES = 16 * 1024 * 1024;

    private static string $csv;
    private static string $emptyCsv;

    public static function setUpBeforeClass(): void
    {
        self::$csv = sys_get_temp_dir() . '/fql-explain-memory-' . getmypid() . '.csv';
        $lines = ['id;city;pad'];
        for ($i = 1; $i <= self::ROWS; $i++) {
            $lines[] = sprintf('%d;city%d;%s', $i, $i % 10, str_repeat('x', 100));
        }
        file_put_contents(self::$csv, implode("\n", $lines) . "\n");

        self::$emptyCsv = sys_get_temp_dir() . '/fql-explain-memory-empty-' . getmypid() . '.csv';
        file_put_contents(self::$emptyCsv, "id;city;pad\n");
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$csv);
        @unlink(self::$emptyCsv);
    }

    public function testAnEarlierPeakOfTheProcessIsNotCounted(): void
    {
        $sql = $this->source() . ' WHERE city = "city3"';
        $this->explain('EXPLAIN ANALYZE', $sql); // warm up: classes loaded

        $big = str_repeat('x', self::BIG_BYTES);
        unset($big);

        foreach ($this->explain('EXPLAIN ANALYZE', $sql) as $row) {
            $this->assertNotNull($row['mem_peak_kb'], $row['phase']);
            $this->assertLessThan(2048, $row['mem_peak_kb'], $row['phase']);
        }
    }

    public function testMemoryTheCallerHoldsIsNotCounted(): void
    {
        $sql = $this->source() . ' WHERE city = "city3"';
        $this->explain('EXPLAIN ANALYZE', $sql);

        $held = str_repeat('y', self::BIG_BYTES);
        $rows = $this->explain('EXPLAIN ANALYZE', $sql);
        $this->assertSame(self::BIG_BYTES, strlen($held));

        foreach ($rows as $row) {
            $this->assertNotNull($row['mem_peak_kb'], $row['phase']);
            $this->assertLessThan(2048, $row['mem_peak_kb'], $row['phase']);
        }
    }

    public function testAPhaseThatCollectsRowsReportsMoreThanAStreamedOne(): void
    {
        $rows = $this->byPhase($this->explain('EXPLAIN ANALYZE', $this->source() . ' ORDER BY id DESC'));
        $this->assertSame(['stream', 'sort'], array_keys($rows));

        // The sort holds every row; the stream hands each one on.
        $this->assertGreaterThan(100, $rows['sort']['mem_peak_kb']);
        $this->assertGreaterThan($rows['stream']['mem_peak_kb'] * 5, $rows['sort']['mem_peak_kb']);
    }

    public function testACteBodyIsChargedToItsOwnPhases(): void
    {
        $sql = sprintf(
            'WITH c AS (SELECT id, city, pad FROM csv(%s, delimiter: ";") ORDER BY id DESC) '
            . 'SELECT id FROM c WHERE city = "city3" UNION ALL SELECT id FROM c WHERE city = "city4"',
            self::$csv
        );
        $rows = $this->byPhase($this->explain('EXPLAIN ANALYZE', $sql));

        $this->assertGreaterThan(100, $rows['c.sort']['mem_peak_kb']);
        $this->assertGreaterThan($rows['where']['mem_peak_kb'] * 5, $rows['c.sort']['mem_peak_kb']);
        $this->assertGreaterThan($rows['union_where']['mem_peak_kb'] * 5, $rows['c.sort']['mem_peak_kb']);
    }

    public function testValuesAreNeverNegativeAndNullWhereAPhaseNeverRan(): void
    {
        $sql = sprintf('SELECT id FROM csv(%s, delimiter: ";") WHERE city = "city3"', self::$emptyCsv);
        $rows = $this->byPhase($this->explain('EXPLAIN ANALYZE', $sql));

        // The stream ran and found no rows; the WHERE never got one to filter.
        $this->assertSame(0, $rows['stream']['rows_out']);
        $this->assertNotNull($rows['stream']['mem_peak_kb']);
        $this->assertGreaterThanOrEqual(0, $rows['stream']['mem_peak_kb']);
        $this->assertNull($rows['where']['mem_peak_kb']);

        foreach ($this->explain('EXPLAIN ANALYZE', $this->source() . ' WHERE city = "city1" LIMIT 5') as $row) {
            $this->assertGreaterThanOrEqual(0, $row['mem_peak_kb'], $row['phase']);
        }
    }

    public function testExplainWithoutAnalyzeMeasuresNothingAndKeepsThePeak(): void
    {
        $big = str_repeat('x', self::BIG_BYTES);
        unset($big);
        $peakBefore = memory_get_peak_usage();

        foreach ($this->explain('EXPLAIN', $this->source() . ' ORDER BY id') as $row) {
            $this->assertNull($row['mem_peak_kb'], $row['phase']);
        }
        $this->assertGreaterThanOrEqual($peakBefore, memory_get_peak_usage());
    }

    public function testExplainAnalyzeResetsThePeakOfTheProcess(): void
    {
        $big = str_repeat('x', self::BIG_BYTES);
        unset($big);
        $this->assertGreaterThan(memory_get_usage() + self::BIG_BYTES, memory_get_peak_usage());

        $this->explain('EXPLAIN ANALYZE', $this->source() . ' WHERE city = "city3"');

        // Documented side effect: the process's peak now starts from the query.
        $this->assertLessThan(memory_get_usage() + self::BIG_BYTES, memory_get_peak_usage());
    }

    private function source(): string
    {
        return sprintf('SELECT id, city, pad FROM csv(%s, delimiter: ";")', self::$csv);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function explain(string $mode, string $sql): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = iterator_to_array(SqlProvider::compile($mode . ' ' . $sql)->toQuery()->execute()->fetchAll(), false);
        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function byPhase(array $rows): array
    {
        return array_column($rows, null, 'phase');
    }
}
