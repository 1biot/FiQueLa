<?php

namespace SQL;

use FQL\Sql\Provider as SqlProvider;
use PHPUnit\Framework\TestCase;

/**
 * EXPLAIN and EXPLAIN ANALYZE show the body of every CTE a query reads as a
 * block of its own — each phase named `<cte>.<phase>` — before the query that
 * reads it, and say how the query got the CTE's rows.
 */
class SqlWithExplainTest extends TestCase
{
    private string $usersJson;
    private string $ordersXml;

    protected function setUp(): void
    {
        $this->usersJson = (string) realpath(__DIR__ . '/../../examples/data/users.json');
        $this->ordersXml = (string) realpath(__DIR__ . '/../../examples/data/orders.xml');
    }

    public function testExplainShowsTheCteBodyBeforeTheQueryThatReadsIt(): void
    {
        $rows = $this->explain('EXPLAIN', $this->spentSql());

        $this->assertSame(
            ['spent.stream', 'spent.join', 'spent.sort', 'stream', 'where'],
            array_column($rows, 'phase')
        );
        $this->assertSame('read CTE spent (in memory: JOIN, ORDER BY)', $rows[3]['note']);
        $this->assertStringStartsWith('INNER JOIN AS o ON id = o.user_id', $rows[1]['note']);
        // A plan has no measurements.
        $this->assertNull($rows[0]['rows_out']);
        $this->assertNull($rows[0]['time_ms']);
    }

    public function testExplainAnalyzeMeasuresTheCteBody(): void
    {
        $rows = $this->byPhase($this->explain('EXPLAIN ANALYZE', $this->spentSql()));

        $this->assertSame(
            ['spent.stream', 'spent.join', 'spent.sort', 'stream', 'where'],
            array_keys($rows)
        );
        $this->assertSame(4, $rows['spent.stream']['rows_out']);
        $this->assertSame([4, 5], [$rows['spent.join']['rows_in'], $rows['spent.join']['rows_out']]);
        $this->assertSame([5, 5], [$rows['spent.sort']['rows_in'], $rows['spent.sort']['rows_out']]);
        $this->assertSame(5, $rows['stream']['rows_out']);
        $this->assertSame([5, 4], [$rows['where']['rows_in'], $rows['where']['rows_out']]);
    }

    public function testExplainAnalyzeSharesAddUpOverTheQueryAndItsCtes(): void
    {
        $rows = $this->explain('EXPLAIN ANALYZE', $this->spentSql());

        foreach ($rows as $row) {
            $this->assertNotNull($row['time_ms']);
            $this->assertGreaterThanOrEqual(0.0, $row['time_ms']);
        }
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($rows, 'duration_pct')), 0.01);
    }

    public function testStreamedCteSaysItStreams(): void
    {
        $rows = $this->byPhase($this->explain(
            'EXPLAIN ANALYZE',
            sprintf('WITH active AS (SELECT id, name FROM json(%s).data.users WHERE id > 1) '
                . 'SELECT name FROM active', $this->usersJson)
        ));

        $this->assertSame(['active.stream', 'active.where', 'stream'], array_keys($rows));
        $this->assertSame([4, 3], [$rows['active.where']['rows_in'], $rows['active.where']['rows_out']]);
        $this->assertSame('read CTE active (streamed)', $rows['stream']['note']);
        $this->assertSame(3, $rows['stream']['rows_out']);
    }

    public function testCteReadTwiceIsMeasuredOnceAndReplayed(): void
    {
        $rows = $this->explain(
            'EXPLAIN ANALYZE',
            sprintf('WITH c AS (SELECT id, name FROM json(%s).data.users) '
                . 'SELECT name FROM c WHERE id = 1 UNION ALL SELECT name FROM c WHERE id = 2', $this->usersJson)
        );
        $byPhase = $this->byPhase($rows);

        $this->assertSame(
            ['c.stream', 'stream', 'where', 'union_stream', 'union_where', 'union'],
            array_column($rows, 'phase')
        );
        $this->assertSame(4, $byPhase['c.stream']['rows_out']);
        $this->assertSame('read CTE c (collected once, replayed)', $byPhase['stream']['note']);
        $this->assertSame('read CTE c (collected once, replayed)', $byPhase['union_stream']['note']);
        $this->assertSame(4, $byPhase['union_stream']['rows_out']);
    }

    public function testJoinedCteShowsItsBodyAndNamesItInTheJoin(): void
    {
        $rows = $this->byPhase($this->explain(
            'EXPLAIN ANALYZE',
            sprintf(
                'WITH s AS (SELECT user_id, total_price FROM xml(%s).orders.order WHERE total_price > 150) '
                . 'SELECT name FROM json(%s).data.users INNER JOIN s AS x ON id = x.user_id',
                $this->ordersXml,
                $this->usersJson
            )
        ));

        $this->assertSame(['s.stream', 's.where', 'stream', 'join'], array_keys($rows));
        $this->assertSame([5, 4], [$rows['s.where']['rows_in'], $rows['s.where']['rows_out']]);
        $this->assertSame('INNER JOIN AS x ON id = x.user_id (CTE s, streamed)', $rows['join']['note']);
        $this->assertSame([4, 4], [$rows['join']['rows_in'], $rows['join']['rows_out']]);
    }

    public function testCteReadByAnotherCteIsListedOnceAndFirst(): void
    {
        $sql = sprintf(
            'WITH c AS (SELECT id, name FROM json(%s).data.users), '
            . 'd AS (SELECT id FROM c WHERE id > 2) '
            . 'SELECT a.name FROM c AS a INNER JOIN d AS dd ON a.id = dd.id',
            $this->usersJson
        );
        $expected = ['c.stream', 'd.stream', 'd.where', 'stream', 'join'];

        $plan = $this->explain('EXPLAIN', $sql);
        $this->assertSame($expected, array_column($plan, 'phase'));
        $this->assertSame('read CTE c (collected once, replayed)', $plan[1]['note']);
        $this->assertSame('INNER JOIN AS dd ON a.id = dd.id (CTE d, streamed)', $plan[4]['note']);

        $analyzed = $this->byPhase($this->explain('EXPLAIN ANALYZE', $sql));
        $this->assertSame($expected, array_keys($analyzed));
        $this->assertSame(4, $analyzed['c.stream']['rows_out']);
        $this->assertSame([4, 2], [$analyzed['d.where']['rows_in'], $analyzed['d.where']['rows_out']]);
        $this->assertSame([4, 2], [$analyzed['join']['rows_in'], $analyzed['join']['rows_out']]);
    }

    public function testCteReadOnlyByAUnionBranchIsShown(): void
    {
        $rows = $this->byPhase($this->explain(
            'EXPLAIN ANALYZE',
            sprintf(
                'WITH r AS (SELECT name FROM json(%s).data.users ORDER BY id DESC LIMIT 2) '
                . 'SELECT name FROM json(%s).data.users WHERE id = 1 UNION ALL SELECT name FROM r',
                $this->usersJson,
                $this->usersJson
            )
        ));

        $this->assertSame(
            ['r.stream', 'r.sort', 'r.limit', 'stream', 'where', 'union_stream', 'union'],
            array_keys($rows)
        );
        $this->assertSame(2, $rows['r.limit']['rows_out']);
        $this->assertSame('read CTE r (in memory: ORDER BY)', $rows['union_stream']['note']);
        $this->assertSame(2, $rows['union_stream']['rows_out']);
    }

    public function testQueryWithoutCteHasNoCteRows(): void
    {
        $rows = $this->explain(
            'EXPLAIN ANALYZE',
            sprintf('SELECT name FROM json(%s).data.users WHERE id > 2', $this->usersJson)
        );

        $this->assertSame(['stream', 'where'], array_column($rows, 'phase'));
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($rows, 'duration_pct')), 0.01);
    }

    private function spentSql(): string
    {
        return sprintf(
            'WITH spent AS ('
            . 'SELECT id, name, o.total_price AS price FROM json(%s).data.users '
            . 'INNER JOIN xml(%s).orders.order AS o ON id = o.user_id ORDER BY price DESC'
            . ') SELECT name, price FROM spent WHERE price > 150',
            $this->usersJson,
            $this->ordersXml
        );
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
        $byPhase = [];
        foreach ($rows as $row) {
            $this->assertIsString($row['phase']);
            $this->assertArrayNotHasKey($row['phase'], $byPhase, 'phase listed twice: ' . $row['phase']);
            $byPhase[$row['phase']] = $row;
        }
        return $byPhase;
    }
}
