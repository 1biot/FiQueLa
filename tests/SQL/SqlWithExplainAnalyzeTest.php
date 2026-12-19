<?php

namespace SQL;

use FQL\Interface\Query;
use FQL\Results\MonotonicClock;
use FQL\Sql\Provider as SqlProvider;
use PHPUnit\Framework\TestCase;

/**
 * EXPLAIN ANALYZE over CTEs: each run measures afresh, a phase's time is its own
 * work (phases do not overlap), a CTE is known by its provider rather than its
 * name, and a CTE several others read is listed and measured once.
 */
class SqlWithExplainAnalyzeTest extends TestCase
{
    private const ROWS = 2000;

    private string $csv;

    protected function setUp(): void
    {
        $this->csv = sys_get_temp_dir() . '/fql-explain-analyze-' . getmypid() . '.csv';
        $this->writeCsv(self::ROWS);
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);
    }

    public function testEachRunOfTheSameQueryMeasuresAfresh(): void
    {
        $query = SqlProvider::compile(
            sprintf('WITH c AS (SELECT id, city FROM csv(%s, delimiter: ";") ORDER BY id DESC) ', $this->csv)
            . 'SELECT id FROM c WHERE city = "city3"'
        )->toQuery();

        // A normal run first: the CTE's rows are kept for it.
        $this->assertCount(self::ROWS / 10, iterator_to_array($query->execute()->fetchAll(), false));

        // ANALYZE still runs and measures the body.
        $first = $this->byPhase($this->rows($query->explainAnalyze()));
        $this->assertSame(self::ROWS, $first['c.stream']['rows_out']);
        $this->assertNotNull($first['c.sort']['mem_peak_kb']);

        // A second ANALYZE reports its own run, not the first one: the file changed.
        $this->writeCsv(500);
        $second = $this->byPhase($this->rows($query->explainAnalyze()));
        $this->assertSame(500, $second['c.stream']['rows_out']);
        $this->assertSame(50, $second['where']['rows_out']);

        // A plain EXPLAIN afterwards is a plan, with nothing measured.
        foreach ($this->rows($query->explain()) as $row) {
            $this->assertNull($row['rows_out'], $row['phase']);
            $this->assertNull($row['time_ms'], $row['phase']);
            $this->assertNull($row['mem_peak_kb'], $row['phase']);
        }
    }

    public function testPhasesDoNotOverlap(): void
    {
        $sql = sprintf(
            'WITH c AS (SELECT id, city FROM csv(%1$s, delimiter: ";") ORDER BY id DESC) '
            . 'SELECT id FROM c INNER JOIN csv(%1$s, delimiter: ";") AS o ON id = o.id WHERE city = "city3" '
            . 'UNION ALL SELECT id FROM c WHERE city = "city4" ORDER BY id',
            $this->csv
        );

        $started = MonotonicClock::seconds();
        $rows = $this->explain($sql);
        $wallMs = (MonotonicClock::seconds() - $started) * 1000;

        // Each phase is charged only while it is the one running, so together they
        // cannot take longer than the whole call. Times that include the phases
        // before them (a sort timed with the stream it reads) would add up to more.
        $this->assertLessThanOrEqual($wallMs, array_sum(array_column($rows, 'time_ms')));
        foreach ($rows as $row) {
            $this->assertGreaterThanOrEqual(0.0, $row['time_ms'], $row['phase']);
            $this->assertGreaterThanOrEqual(0.0, $row['mem_peak_kb'], $row['phase']);
        }
    }

    public function testACteNameReusedByANestedWithIsADifferentCte(): void
    {
        $rows = $this->explain(sprintf(
            'WITH c AS (SELECT id FROM csv(%1$s, delimiter: ";") WHERE city = "city1") SELECT id FROM c '
            . 'UNION ALL WITH c AS (SELECT id FROM csv(%1$s, delimiter: ";") WHERE city = "city2" LIMIT 3) '
            . 'SELECT id FROM c',
            $this->csv
        ));

        $this->assertSame(
            ['c.stream', 'c.where', 'c.stream', 'c.where', 'c.limit', 'stream', 'union_stream', 'union'],
            array_column($rows, 'phase')
        );
        // First the CTE of the query's own FROM, then the one of the branch.
        $this->assertSame(self::ROWS / 10, $rows[1]['rows_out']);
        $this->assertSame(3, $rows[4]['rows_out']);
        // Each is read once: the branch's `c` does not count as a second read of the outer one.
        $this->assertSame('read CTE c (streamed)', $rows[5]['note']);
        $this->assertSame('read CTE c (streamed)', $rows[6]['note']);
    }

    public function testACteSeveralCtesReadIsListedAndRunOnce(): void
    {
        $rows = $this->explain(sprintf(
            'WITH x AS (SELECT id, city FROM csv(%s, delimiter: ";") WHERE city = "city1"), '
            . 'a AS (SELECT id FROM x WHERE id > 100), '
            . 'b AS (SELECT id FROM x WHERE id > 1000) '
            . 'SELECT id FROM a INNER JOIN b AS bb ON id = bb.id',
            $this->csv
        ));

        $this->assertSame(
            ['x.stream', 'x.where', 'a.stream', 'a.where', 'b.stream', 'b.where', 'stream', 'join'],
            array_column($rows, 'phase')
        );
        $byPhase = $this->byPhase($rows);
        $this->assertSame(self::ROWS, $byPhase['x.stream']['rows_out']);
        $this->assertSame('read CTE x (collected once, replayed)', $byPhase['a.stream']['note']);
        $this->assertSame('read CTE x (collected once, replayed)', $byPhase['b.stream']['note']);
    }

    public function testAUnionBranchWithOrderByShowsItsPhases(): void
    {
        $rows = $this->explain(sprintf(
            'WITH c AS (SELECT id FROM csv(%1$s, delimiter: ";") WHERE city = "city1") '
            . 'SELECT id FROM csv(%1$s, delimiter: ";") WHERE city = "city2" '
            . 'UNION ALL SELECT id FROM c ORDER BY id DESC',
            $this->csv
        ));

        $this->assertSame(
            ['c.stream', 'c.where', 'stream', 'where', 'union_stream', 'union_sort', 'union'],
            array_column($rows, 'phase')
        );
        $byPhase = $this->byPhase($rows);
        $this->assertSame(self::ROWS / 10, $byPhase['c.where']['rows_out']);
        $this->assertSame(self::ROWS / 10, $byPhase['union_sort']['rows_out']);
        $this->assertSame(self::ROWS / 10 * 2, array_sum([$byPhase['where']['rows_out'], $byPhase['union']['rows_out']]));
    }

    public function testALimitThatStopsReadingACteEarly(): void
    {
        $rows = $this->byPhase($this->explain(sprintf(
            'WITH c AS (SELECT id FROM csv(%s, delimiter: ";") WHERE city = "city1") SELECT id FROM c LIMIT 3',
            $this->csv
        )));

        $this->assertSame(['c.stream', 'c.where', 'stream', 'limit'], array_keys($rows));
        // The body stopped after the third row it gave.
        $this->assertSame(3, $rows['c.where']['rows_out']);
        $this->assertLessThan(self::ROWS, $rows['c.stream']['rows_out']);
        $this->assertSame(3, $rows['limit']['rows_out']);
        foreach ($rows as $phase => $row) {
            $this->assertNotNull($row['mem_peak_kb'], $phase);
        }
    }

    private function writeCsv(int $rows): void
    {
        $lines = ['id;city'];
        for ($i = 1; $i <= $rows; $i++) {
            $lines[] = sprintf('%d;city%d', $i, $i % 10);
        }
        file_put_contents($this->csv, implode("\n", $lines) . "\n");
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function explain(string $sql): array
    {
        return $this->rows(SqlProvider::compile('EXPLAIN ANALYZE ' . $sql)->toQuery());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(Query $query): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = iterator_to_array($query->execute()->fetchAll(), false);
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
