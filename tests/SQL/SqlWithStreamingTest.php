<?php

namespace SQL;

use FQL\Interface\Query as QueryInterface;
use FQL\Query\Query;
use FQL\Results\InMemory;
use FQL\Results\Stream;
use FQL\Sql\Provider as SqlProvider;
use FQL\Stream\QueryResultStreamProvider;
use PHPUnit\Framework\TestCase;

/**
 * A CTE read from FROM is not buffered by the builder: its body runs only when
 * the outer statement reads it, and its rows are kept in memory only when the
 * body itself needs them all (JOIN or ORDER BY). These tests pin which result
 * class each side of a WITH statement gets, alone and combined with ORDER BY,
 * JOIN and UNION.
 */
class SqlWithStreamingTest extends TestCase
{
    private const BIG_ROWS = 30000;

    private string $usersJson;
    private string $ordersXml;
    private string $bigCsv;

    protected function setUp(): void
    {
        $this->usersJson = (string) realpath(__DIR__ . '/../../examples/data/users.json');
        $this->ordersXml = (string) realpath(__DIR__ . '/../../examples/data/orders.xml');
        $this->bigCsv = '';
    }

    protected function tearDown(): void
    {
        if ($this->bigCsv !== '' && is_file($this->bigCsv)) {
            unlink($this->bigCsv);
        }
    }

    public function testBuildDoesNotExecuteCteBody(): void
    {
        $query = $this->build(
            'WITH active AS (SELECT id, name FROM json(%s).data.users WHERE id > 0) SELECT name FROM active',
            $this->usersJson
        );

        $provider = $this->sourceOf($query);
        $this->assertInstanceOf(QueryResultStreamProvider::class, $provider);
        $this->assertNull($this->bodyResultOf($provider), 'the CTE body must not run before the outer query is read');
        $this->assertSame('active', $provider->provideSource());
    }

    public function testCteWithoutJoinOrOrderByStreams(): void
    {
        $query = $this->build(
            'WITH active AS (SELECT id, name FROM json(%s).data.users WHERE id > 1) SELECT name FROM active',
            $this->usersJson
        );

        $result = $query->execute();
        $rows = iterator_to_array($result->fetchAll(), false);

        $this->assertInstanceOf(Stream::class, $result);
        $this->assertInstanceOf(Stream::class, $this->bodyResultOf($this->sourceOf($query)));
        $this->assertSame(['John Doe 2', 'John Doe 3', 'John Doe 4'], array_column($rows, 'name'));
    }

    public function testStreamedCteCanBeReadMoreThanOnce(): void
    {
        $result = $this->build(
            'WITH active AS (SELECT id, name FROM json(%s).data.users WHERE id > 2) SELECT id FROM active',
            $this->usersJson
        )->execute();

        $this->assertCount(2, $result);
        $this->assertSame([3, 4], array_column(iterator_to_array($result->fetchAll(), false), 'id'));
        $this->assertSame([3, 4], array_column(iterator_to_array($result->fetchAll(), false), 'id'));
    }

    public function testStreamedCteKeepsMemoryFlat(): void
    {
        $this->bigCsv = $this->writeBigCsv();

        gc_collect_cycles();
        $before = memory_get_usage();
        $query = $this->build(
            'WITH c AS (SELECT id, name, pad FROM csv(%s)) SELECT id FROM c WHERE id > 10',
            $this->bigCsv
        );
        $result = $query->execute();
        $first = null;
        foreach ($result->getIterator() as $row) {
            $first = $row;
            break;
        }
        $grown = memory_get_usage() - $before;

        $this->assertEquals(['id' => 11], $first);
        // 30 000 rows held as arrays take well over 10 MB; reading the first one
        // of a streamed CTE must not come anywhere near that.
        $this->assertLessThan(4 * 1024 * 1024, $grown, sprintf('memory grew by %d bytes', $grown));
        $this->assertCount(self::BIG_ROWS - 10, $result);
    }

    public function testCteBodyWithOrderByIsInMemoryButOuterStreams(): void
    {
        $query = $this->build(
            'WITH sorted AS (SELECT id, name FROM json(%s).data.users ORDER BY id DESC) '
            . 'SELECT id FROM sorted WHERE id < 4',
            $this->usersJson
        );

        $result = $query->execute();
        $ids = array_column(iterator_to_array($result->fetchAll(), false), 'id');

        $this->assertInstanceOf(Stream::class, $result);
        $this->assertInstanceOf(InMemory::class, $this->bodyResultOf($this->sourceOf($query)));
        $this->assertSame([3, 2, 1], $ids);
    }

    public function testOuterOrderByOverStreamedCteIsInMemory(): void
    {
        $query = $this->build(
            'WITH active AS (SELECT id, name FROM json(%s).data.users) '
            . 'SELECT id FROM active ORDER BY id DESC LIMIT 2',
            $this->usersJson
        );

        $result = $query->execute();
        $ids = array_column(iterator_to_array($result->fetchAll(), false), 'id');

        $this->assertInstanceOf(InMemory::class, $result);
        $this->assertInstanceOf(Stream::class, $this->bodyResultOf($this->sourceOf($query)));
        $this->assertSame([4, 3], $ids);
    }

    public function testCteBodyWithJoinIsInMemoryButOuterStreams(): void
    {
        $query = $this->build(
            'WITH spent AS ('
            . 'SELECT id, name, o.total_price AS price FROM json(%s).data.users '
            . 'INNER JOIN xml(%s).orders.order AS o ON id = o.user_id'
            . ') SELECT name, price FROM spent WHERE price > 150',
            $this->usersJson,
            $this->ordersXml
        );

        $result = $query->execute();
        $rows = iterator_to_array($result->fetchAll(), false);

        $this->assertInstanceOf(Stream::class, $result);
        $this->assertInstanceOf(InMemory::class, $this->bodyResultOf($this->sourceOf($query)));
        $this->assertSame(['John Doe', 'John Doe 2', 'John Doe 2', 'John Doe 2'], array_column($rows, 'name'));
        $this->assertEquals([200, 600, 600, 600], array_column($rows, 'price'));
    }

    public function testOuterJoinOnStreamedCteIsInMemory(): void
    {
        $query = $this->build(
            'WITH active AS (SELECT id, name FROM json(%s).data.users WHERE id < 3) '
            . 'SELECT name, o.total_price AS price FROM active '
            . 'INNER JOIN xml(%s).orders.order AS o ON id = o.user_id',
            $this->usersJson,
            $this->ordersXml
        );

        $result = $query->execute();
        $rows = iterator_to_array($result->fetchAll(), false);

        $this->assertInstanceOf(InMemory::class, $result);
        $this->assertInstanceOf(Stream::class, $this->bodyResultOf($this->sourceOf($query)));
        $this->assertCount(5, $rows);
        $this->assertEquals([100, 200, 600, 600, 600], array_column($rows, 'price'));
    }

    public function testCteReferencedTwiceIsCollectedOnceAndReplayed(): void
    {
        $query = $this->build(
            'WITH active AS (SELECT id, name FROM json(%s).data.users WHERE id < 3) '
            . 'SELECT name FROM active '
            . 'UNION ALL SELECT name FROM active',
            $this->usersJson
        );

        $result = $query->execute();
        $rows = iterator_to_array($result->fetchAll(), false);

        $this->assertInstanceOf(Stream::class, $result);
        // Both references read through the same provider, which collects the body's
        // rows on the first read and replays them for the second.
        $provider = $this->sourceOf($query);
        $this->assertSame($provider, $this->sourceOf($this->unionQueries($query)[0]));
        $collected = $this->bodyResultOf($provider);
        $this->assertInstanceOf(InMemory::class, $collected);
        $this->assertCount(2, $collected);
        $this->assertSame(['John Doe', 'John Doe 2', 'John Doe', 'John Doe 2'], array_column($rows, 'name'));

        // Reading the result again replays the same collected rows.
        $this->assertCount(4, iterator_to_array($result->fetchAll(), false));
        $this->assertSame($collected, $this->bodyResultOf($provider));
    }

    public function testUnionOfStreamedCteDeduplicatesAndStreams(): void
    {
        $query = $this->build(
            'WITH active AS (SELECT id, name FROM json(%s).data.users WHERE id < 3) '
            . 'SELECT name FROM active '
            . 'UNION SELECT name FROM json(%s).data.users WHERE id < 4',
            $this->usersJson,
            $this->usersJson
        );

        $result = $query->execute();
        $rows = iterator_to_array($result->fetchAll(), false);

        $this->assertInstanceOf(Stream::class, $result);
        $this->assertSame(['John Doe', 'John Doe 2', 'John Doe 3'], array_column($rows, 'name'));
    }

    public function testUnionOfCteWithOrderByRunsTheBodyOnce(): void
    {
        $query = $this->build(
            'WITH sorted AS (SELECT id, name FROM json(%s).data.users ORDER BY id DESC) '
            . 'SELECT id FROM sorted WHERE id > 2 '
            . 'UNION ALL SELECT id FROM sorted WHERE id <= 2',
            $this->usersJson
        );

        $result = $query->execute();
        $ids = array_column(iterator_to_array($result->fetchAll(), false), 'id');

        $this->assertInstanceOf(Stream::class, $result);
        $provider = $this->sourceOf($query);
        $this->assertSame($provider, $this->sourceOf($this->unionQueries($query)[0]));
        $sorted = $this->bodyResultOf($provider);
        $this->assertInstanceOf(InMemory::class, $sorted);
        $this->assertSame([4, 3, 2, 1], $ids);
        // Reading again replays the kept in-memory result instead of sorting a second time.
        iterator_to_array($result->fetchAll(), false);
        $this->assertSame($sorted, $this->bodyResultOf($provider));
    }

    public function testUnionWithOuterOrderByIsInMemory(): void
    {
        $query = $this->build(
            'WITH active AS (SELECT id, name FROM json(%s).data.users) '
            . 'SELECT id FROM active WHERE id < 3 ORDER BY id DESC '
            . 'UNION ALL SELECT id FROM active WHERE id >= 3',
            $this->usersJson
        );

        $result = $query->execute();
        $ids = array_column(iterator_to_array($result->fetchAll(), false), 'id');

        $this->assertInstanceOf(InMemory::class, $result);
        $this->assertInstanceOf(InMemory::class, $this->bodyResultOf($this->sourceOf($query)));
        $this->assertSame([2, 1, 3, 4], $ids);
    }

    public function testCteReadOnlyByUnionBranchStreams(): void
    {
        $query = $this->build(
            'WITH rest AS (SELECT name FROM json(%s).data.users WHERE id > 2) '
            . 'SELECT name FROM json(%s).data.users WHERE id = 1 '
            . 'UNION ALL SELECT name FROM rest',
            $this->usersJson,
            $this->usersJson
        );

        $result = $query->execute();
        $rows = iterator_to_array($result->fetchAll(), false);

        $this->assertInstanceOf(Stream::class, $result);
        // The branch reads the CTE from its own FROM, so it gets a lazy provider too.
        $branchSource = $this->sourceOf($this->unionQueries($query)[0]);
        $this->assertInstanceOf(Stream::class, $this->bodyResultOf($branchSource));
        $this->assertSame(['John Doe', 'John Doe 3', 'John Doe 4'], array_column($rows, 'name'));
    }

    public function testCteJoinedOnceReadsThroughItsProvider(): void
    {
        $query = $this->build(
            'WITH spent AS (SELECT user_id, total_price FROM xml(%s).orders.order WHERE total_price > 150) '
            . 'SELECT name, s.total_price AS price FROM json(%s).data.users '
            . 'INNER JOIN spent AS s ON id = s.user_id',
            $this->ordersXml,
            $this->usersJson
        );

        $result = $query->execute();
        $rows = iterator_to_array($result->fetchAll(), false);

        $this->assertInstanceOf(InMemory::class, $result);
        // A JOIN reads a CTE through its provider too, so EXPLAIN can show the body;
        // with one reference the provider streams it.
        $joins = (new \ReflectionProperty(Query::class, 'joins'))->getValue($query);
        $this->assertIsArray($joins);
        $joined = $joins[0]['table'] ?? null;
        $this->assertInstanceOf(Query::class, $joined);
        $this->assertInstanceOf(Stream::class, $this->bodyResultOf($this->sourceOf($joined)));
        $this->assertSame(['John Doe', 'John Doe 2', 'John Doe 2', 'John Doe 2'], array_column($rows, 'name'));
    }

    public function testCteReferencedFromFromAndTwoJoins(): void
    {
        $query = $this->build(
            'WITH c AS (SELECT id, name FROM json(%s).data.users WHERE id < 4) '
            . 'SELECT a.name, b.id, d.name AS other FROM c AS a '
            . 'INNER JOIN c AS b ON a.id = b.id '
            . 'LEFT JOIN c AS d ON a.id = d.id',
            $this->usersJson
        );

        $rows = iterator_to_array($query->execute()->fetchAll(), false);

        $this->assertSame(['John Doe', 'John Doe 2', 'John Doe 3'], array_column($rows, 'a.name'));
        $this->assertSame([1, 2, 3], array_column($rows, 'b.id'));
        $this->assertSame(['John Doe', 'John Doe 2', 'John Doe 3'], array_column($rows, 'other'));
        // Every reference reads through the one provider of the CTE.
        $joins = (new \ReflectionProperty(Query::class, 'joins'))->getValue($query);
        $this->assertIsArray($joins);
        $provider = $this->sourceOf($query);
        foreach ($joins as $join) {
            $this->assertSame($provider, $this->sourceOf($join['table']));
        }
    }

    public function testCteJoinedTwiceWithoutFrom(): void
    {
        $query = $this->build(
            'WITH c AS (SELECT user_id, total_price FROM xml(%s).orders.order) '
            . 'SELECT name, x.total_price AS price, y.total_price AS other FROM json(%s).data.users '
            . 'INNER JOIN c AS x ON id = x.user_id '
            . 'INNER JOIN c AS y ON id = y.user_id '
            . 'WHERE x.total_price = 100',
            $this->ordersXml,
            $this->usersJson
        );

        $rows = iterator_to_array($query->execute()->fetchAll(), false);

        $this->assertSame(['John Doe', 'John Doe'], array_column($rows, 'name'));
        $this->assertEquals([100, 100], array_column($rows, 'price'));
        $this->assertEquals([100, 200], array_column($rows, 'other'));
    }

    public function testCteReadByAnotherCteAndByTheOuterQuery(): void
    {
        $query = $this->build(
            'WITH c AS (SELECT id, name FROM json(%s).data.users), '
            . 'd AS (SELECT id FROM c WHERE id > 2) '
            . 'SELECT a.name FROM c AS a INNER JOIN d AS dd ON a.id = dd.id',
            $this->usersJson
        );

        $result = $query->execute();
        $rows = iterator_to_array($result->fetchAll(), false);

        $this->assertInstanceOf(InMemory::class, $result);
        $this->assertSame(['John Doe 3', 'John Doe 4'], array_column($rows, 'a.name'));
    }

    public function testCteReadByJoinedSubquery(): void
    {
        $query = $this->build(
            'WITH c AS (SELECT id, name FROM json(%s).data.users) '
            . 'SELECT a.name FROM c AS a '
            . 'INNER JOIN (SELECT id FROM c WHERE id = 2) AS s ON a.id = s.id',
            $this->usersJson
        );

        $rows = iterator_to_array($query->execute()->fetchAll(), false);

        $this->assertSame(['John Doe 2'], array_column($rows, 'a.name'));
    }

    public function testReplayedCteKeepsRowsSerialized(): void
    {
        $this->bigCsv = $this->writeBigCsv();

        gc_collect_cycles();
        $before = memory_get_usage();
        $result = $this->build(
            'WITH c AS (SELECT id, name, pad FROM csv(%s)) '
            . 'SELECT id FROM c WHERE id <= 5 UNION ALL SELECT id FROM c WHERE id > %s',
            $this->bigCsv,
            (string) (self::BIG_ROWS - 5)
        )->execute();
        $ids = array_column(iterator_to_array($result->fetchAll(), false), 'id');
        $grown = memory_get_usage() - $before;

        $this->assertEquals([1, 2, 3, 4, 5, 29996, 29997, 29998, 29999, 30000], $ids);
        // 30 000 rows held as arrays take well over 10 MB; the collected rows are
        // serialized and stay in memory only up to 8 MB.
        $this->assertLessThan(10 * 1024 * 1024, $grown, sprintf('memory grew by %d bytes', $grown));
    }

    public function testUnionAfterUnionAllOverCteDeduplicatesEverything(): void
    {
        $rows = iterator_to_array($this->build(
            'WITH c AS (SELECT id, name FROM json(%s).data.users WHERE id < 3) '
            . 'SELECT name FROM c UNION ALL SELECT name FROM c UNION SELECT name FROM c',
            $this->usersJson
        )->execute()->fetchAll(), false);

        $this->assertSame(['John Doe', 'John Doe 2'], array_column($rows, 'name'));
    }

    private function build(string $sql, string ...$paths): QueryInterface
    {
        return SqlProvider::compile(sprintf($sql, ...$paths))->toQuery();
    }

    private function sourceOf(QueryInterface $query): \FQL\Interface\Stream
    {
        $this->assertInstanceOf(Query::class, $query);
        $stream = (new \ReflectionProperty(Query::class, 'stream'))->getValue($query);
        $this->assertInstanceOf(\FQL\Interface\Stream::class, $stream);
        return $stream;
    }

    private function bodyResultOf(\FQL\Interface\Stream $provider): mixed
    {
        $this->assertInstanceOf(QueryResultStreamProvider::class, $provider);
        return (new \ReflectionProperty(QueryResultStreamProvider::class, 'results'))->getValue($provider);
    }

    /**
     * @return QueryInterface[]
     */
    private function unionQueries(QueryInterface $query): array
    {
        /** @var array<int, array{type: string, query: QueryInterface}> $unions */
        $unions = (new \ReflectionProperty(Query::class, 'unions'))->getValue($query);
        return array_column($unions, 'query');
    }

    private function writeBigCsv(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fql-cte-');
        $handle = fopen($path, 'w');
        $this->assertNotFalse($handle);
        fputcsv($handle, ['id', 'name', 'pad'], ',', '"', '\\');
        for ($i = 1; $i <= self::BIG_ROWS; $i++) {
            fputcsv($handle, [$i, 'name' . $i, str_repeat('x', 100)], ',', '"', '\\');
        }
        fclose($handle);
        return $path;
    }
}
