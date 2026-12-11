<?php

namespace Results;

use FQL\Query\Provider;
use FQL\Results\Stream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ORDER BY with OFFSET: the sort passes the rows OFFSET drops on without
 * restoring them. Whatever path a query takes, the rows must equal a slice of
 * the fully sorted result.
 */
class SortOffsetTest extends TestCase
{
    private const ROWS = 1200;

    private static string $file;

    /** @var array<string, list<array<int|string, mixed>>> */
    private static array $sorted = [];

    public static function setUpBeforeClass(): void
    {
        $rows = [];
        for ($id = 1; $id <= self::ROWS; $id++) {
            $row = [
                'id' => $id,
                'score' => ($id * 37) % 101, // many ties
                'grp' => 'g' . ($id % 7),
                'price' => $id / 8,
                'name' => 'n' . $id,
                'nested' => ['a' => ['b' => $id]],
            ];
            if ($id % 5 === 0) {
                $row['opt'] = null;
            } elseif ($id % 7 !== 0) {
                $row['opt'] = $id % 13 + 1; // missing on every 7th row
            }
            $rows[] = $row;
        }
        self::$file = sys_get_temp_dir() . '/fql-sort-offset-' . uniqid('', true) . '.ndjson';
        file_put_contents(self::$file, implode("\n", array_map('json_encode', $rows)) . "\n");
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$file);
        self::$sorted = [];
    }

    /**
     * The edge cases of the heap itself (every skip around its size, both row
     * forms) are in BoundedSortHeapTest; these check the query path.
     */
    #[DataProvider('limitOffsetCases')]
    public function testLimitAndOffsetReturnTheSliceOfTheSortedRows(string $orderBy, int $limit, int $offset): void
    {
        $expected = array_slice($this->sortedRows($orderBy), $offset, $limit);
        $sql = sprintf('SELECT * FROM %s ORDER BY %s LIMIT %d OFFSET %d', $this->source(), $orderBy, $limit, $offset);

        $this->assertSame($expected, iterator_to_array(Provider::fql($sql)->execute(), false));
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function limitOffsetCases(): array
    {
        $cases = [
            ['score DESC', 5, 0],
            ['score DESC', 5, 100],
            ['score DESC', 5, self::ROWS - 2],
            ['score DESC', 5, self::ROWS],
            ['score DESC', 5, self::ROWS + 10],
            ['score DESC', self::ROWS + 100, 3],
            // up to 1000 kept rows the heap holds arrays, above that serialized rows
            ['score DESC', 1, 999],
            ['score DESC', 1, 1000],
            ['score ASC', 200, 1100],
            ['grp ASC, score DESC', 5, 100],
            ['grp ASC, score DESC', 500, 501],
            // NULL and missing keys
            ['opt ASC', 5, 100],
            ['opt ASC', 5, 1050],
            ['opt DESC, price DESC', 7, 1000],
        ];

        $named = [];
        foreach ($cases as [$orderBy, $limit, $offset]) {
            $named[sprintf('%s LIMIT %d OFFSET %d', $orderBy, $limit, $offset)] = [$orderBy, $limit, $offset];
        }

        return $named;
    }

    #[DataProvider('offsetOnlyCases')]
    public function testOffsetWithoutLimitReturnsTheRestOfTheSortedRows(string $orderBy, int $offset): void
    {
        $expected = array_slice($this->sortedRows($orderBy), $offset);
        $sql = sprintf('SELECT * FROM %s ORDER BY %s OFFSET %d', $this->source(), $orderBy, $offset);

        $this->assertSame($expected, iterator_to_array(Provider::fql($sql)->execute(), false));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function offsetOnlyCases(): array
    {
        $cases = [
            ['score DESC', 0],
            ['score DESC', 600],
            ['score DESC', self::ROWS],
            ['score DESC', self::ROWS + 50],
            ['grp ASC, score DESC', 1],
            ['opt ASC', self::ROWS - 1],
        ];

        $named = [];
        foreach ($cases as [$orderBy, $offset]) {
            $named[sprintf('%s OFFSET %d', $orderBy, $offset)] = [$orderBy, $offset];
        }

        return $named;
    }

    public function testEmptyInputGivesNoRows(): void
    {
        $where = sprintf('SELECT * FROM %s WHERE id < 0 ORDER BY score DESC', $this->source());

        $this->assertSame([], iterator_to_array(Provider::fql($where . ' LIMIT 5 OFFSET 2')->execute(), false));
        $this->assertSame([], iterator_to_array(Provider::fql($where . ' OFFSET 2')->execute(), false));
        $this->assertSame([], iterator_to_array(Provider::fql($where . ' LIMIT 1500 OFFSET 2')->execute(), false));
    }

    public function testLimitZeroGivesNoRows(): void
    {
        $sql = sprintf('SELECT * FROM %s ORDER BY score DESC', $this->source());

        $this->assertSame([], iterator_to_array(Provider::fql($sql)->limit(0)->execute(), false));
        $this->assertSame([], iterator_to_array(Provider::fql($sql)->limit(0, 10)->execute(), false));
        $this->assertSame([], iterator_to_array(Provider::fql($sql)->limit(0, 1100)->execute(), false));
    }

    #[DataProvider('otherClauseCases')]
    public function testOtherClausesKeepTheirRows(string $query, int $limit, int $offset): void
    {
        $sql = sprintf($query, $this->source(), $this->source());
        $expected = array_slice(iterator_to_array(Provider::fql($sql)->execute(), false), $offset, $limit);
        $limited = sprintf('%s LIMIT %d OFFSET %d', $sql, $limit, $offset);

        $this->assertSame($expected, iterator_to_array(Provider::fql($limited)->execute(), false));
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function otherClauseCases(): array
    {
        return [
            'DISTINCT' => ['SELECT DISTINCT grp, score FROM %s ORDER BY score DESC, grp ASC', 7, 20],
            'DISTINCT past the end' => ['SELECT DISTINCT grp, score FROM %s ORDER BY score DESC, grp ASC', 7, 700],
            'GROUP BY + HAVING' => [
                'SELECT grp, COUNT(id) AS n, SUM(score) AS total FROM %s GROUP BY grp HAVING n > 100'
                    . ' ORDER BY total DESC',
                3,
                2,
            ],
            'WHERE' => ['SELECT id, score FROM %s WHERE score > 50 ORDER BY score ASC, id DESC', 50, 400],
            'JOIN' => [
                'SELECT id, score, b.name FROM %s INNER JOIN %s AS b ON id = id ORDER BY score DESC, id ASC',
                7,
                1100,
            ],
            'LEFT JOIN serialized heap' => [
                'SELECT id, opt, b.price FROM %s LEFT JOIN %s AS b ON opt = id ORDER BY opt DESC, id ASC',
                300,
                800,
            ],
            'UNION in WITH' => [
                'WITH u AS (SELECT id, score FROM %s WHERE id <= 600 UNION ALL SELECT id, score FROM %s WHERE id > 600)'
                    . ' SELECT id, score FROM u ORDER BY score DESC',
                5,
                1190,
            ],
        ];
    }

    public function testUnionLimitsOnlyTheLastBranch(): void
    {
        $sql = sprintf(
            'SELECT id FROM %s WHERE id < 4 UNION ALL SELECT id FROM %s ORDER BY score DESC LIMIT 4 OFFSET 1000',
            $this->source(),
            $this->source()
        );
        $expected = array_merge(
            [['id' => 1], ['id' => 2], ['id' => 3]],
            array_map(
                static fn (array $row): array => ['id' => $row['id']],
                array_slice($this->sortedRows('score DESC'), 1000, 4)
            )
        );

        $this->assertSame($expected, iterator_to_array(Provider::fql($sql)->execute(), false));
    }

    public function testEveryPassAndAnEarlyStopGiveTheSameRows(): void
    {
        foreach (['LIMIT 5 OFFSET 1100', 'LIMIT 5 OFFSET 20', 'OFFSET 1100'] as $clause) {
            $expected = preg_match('/LIMIT (\d+) OFFSET (\d+)/', $clause, $m)
                ? array_slice($this->sortedRows('score DESC'), (int) $m[2], (int) $m[1])
                : array_slice($this->sortedRows('score DESC'), 1100);
            $sql = sprintf('SELECT * FROM %s ORDER BY score DESC %s', $this->source(), $clause);

            $stream = Provider::fql($sql)->execute(Stream::class);
            $first = [];
            foreach ($stream as $row) {
                $first[] = $row;
                if (count($first) === 2) {
                    break;
                }
            }
            $this->assertSame(array_slice($expected, 0, 2), $first, $clause);
            $this->assertSame($expected, iterator_to_array($stream, false), $clause);
            $this->assertSame($expected, iterator_to_array($stream, false), $clause);
            $this->assertSame(count($expected), $stream->count(), $clause);

            $default = Provider::fql($sql)->execute();
            $this->assertSame($expected, iterator_to_array($default, false), $clause);
            $this->assertSame($expected, iterator_to_array($default, false), $clause);
        }
    }

    public function testStoppingEarlyAfterAnOffsetClosesTheTemporaryStream(): void
    {
        $result = Provider::fql(sprintf('SELECT * FROM %s ORDER BY score DESC OFFSET 1100', $this->source()))
            ->execute(Stream::class);
        // Collect earlier garbage first: freeing it may close streams of other tests.
        gc_collect_cycles();
        $before = count(get_resources('stream'));

        foreach ($result as $row) {
            break;
        }
        gc_collect_cycles();

        $this->assertSame($before, count(get_resources('stream')));
    }

    public function testExplainAnalyzeCountsTheRowsOffsetDrops(): void
    {
        $cases = [
            // ORDER BY ... LIMIT: the heap keeps offset + limit rows.
            'LIMIT 5 OFFSET 20' => [25, 25, 5],
            'LIMIT 5 OFFSET 1100' => [1105, 1105, 5],
            'LIMIT 5 OFFSET 1300' => [1200, 1200, 0],
            // OFFSET only: the full sort passes every row on.
            'OFFSET 1190' => [1200, 1200, 10],
        ];
        foreach ($cases as $clause => [$sortOut, $limitIn, $limitOut]) {
            $sql = sprintf('EXPLAIN ANALYZE SELECT * FROM %s ORDER BY score DESC %s', $this->source(), $clause);
            $phases = array_column(iterator_to_array(Provider::fql($sql)->execute(), false), null, 'phase');

            $this->assertSame(self::ROWS, $phases['sort']['rows_in'], $clause);
            $this->assertSame($sortOut, $phases['sort']['rows_out'], $clause);
            $this->assertSame($limitIn, $phases['limit']['rows_in'], $clause);
            $this->assertSame($limitOut, $phases['limit']['rows_out'], $clause);
        }
    }

    private function source(): string
    {
        return 'ndjson(' . self::$file . ')';
    }

    /**
     * @return list<array<int|string, mixed>>
     */
    private function sortedRows(string $orderBy): array
    {
        return self::$sorted[$orderBy] ??= iterator_to_array(
            Provider::fql(sprintf('SELECT * FROM %s ORDER BY %s', $this->source(), $orderBy))->execute(),
            false
        );
    }
}
