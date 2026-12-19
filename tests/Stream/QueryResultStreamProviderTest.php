<?php

namespace Stream;

use FQL\Exception\InvalidArgumentException;
use FQL\Exception\InvalidFormatException;
use FQL\Query\Provider;
use FQL\Stream\QueryResultStreamProvider;
use PHPUnit\Framework\TestCase;

class QueryResultStreamProviderTest extends TestCase
{
    private string $usersJson;

    protected function setUp(): void
    {
        $this->usersJson = (string) realpath(__DIR__ . '/../../examples/data/users.json');
    }

    public function testStreamsRowsOfTheWrappedQuery(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());

        $rows = iterator_to_array($provider->getStreamGenerator(null), false);
        $this->assertSame([3, 4], array_column($rows, 'id'));

        $viaQuery = iterator_to_array($provider->query()->select('name')->execute()->fetchAll(), false);
        $this->assertSame(['John Doe 3', 'John Doe 4'], array_column($viaQuery, 'name'));
    }

    public function testReplayCollectsTheRowsOnce(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery(), 'cte', replay: true);

        $first = iterator_to_array($provider->getStreamGenerator(null), false);
        $results = (new \ReflectionProperty(QueryResultStreamProvider::class, 'results'))->getValue($provider);
        $second = iterator_to_array($provider->getStreamGenerator(null), false);

        $this->assertInstanceOf(\FQL\Results\InMemory::class, $results);
        $this->assertSame([3, 4], array_column($first, 'id'));
        $this->assertSame($first, $second);
        $this->assertSame(
            $results,
            (new \ReflectionProperty(QueryResultStreamProvider::class, 'results'))->getValue($provider)
        );
    }

    public function testWithoutReplayAStreamedResultStaysAStream(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());
        iterator_to_array($provider->getStreamGenerator(null), false);

        $results = (new \ReflectionProperty(QueryResultStreamProvider::class, 'results'))->getValue($provider);
        $this->assertInstanceOf(\FQL\Results\Stream::class, $results);
    }

    public function testPathIsResolvedLikeResultStreamProvider(): void
    {
        // Rows are a list, so a named path finds nothing — the same as the
        // in-memory ResultStreamProvider that used to back a CTE.
        $provider = new QueryResultStreamProvider($this->usersQuery());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Key 'users' not found.");
        iterator_to_array($provider->getStreamGenerator('users'));
    }

    public function testAllPathStreamsEveryRow(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());

        $this->assertCount(2, iterator_to_array($provider->getStreamGenerator('*'), false));
        $this->assertCount(2, iterator_to_array($provider->getStreamGenerator(''), false));
    }

    public function testProvideSourceUsesTheLabel(): void
    {
        $this->assertSame('results(query)', (new QueryResultStreamProvider($this->usersQuery()))->provideSource());
        $this->assertSame('cte', (new QueryResultStreamProvider($this->usersQuery(), 'cte'))->provideSource());
    }

    public function testStrategySaysHowTheRowsAreRead(): void
    {
        $this->assertSame('streamed', (new QueryResultStreamProvider($this->usersQuery()))->strategy());
        $this->assertSame(
            'collected once, replayed',
            (new QueryResultStreamProvider($this->usersQuery(), replay: true))->strategy()
        );
        $sorted = $this->usersQuery()->orderBy('id', \FQL\Enum\Sort::DESC);
        $this->assertSame('in memory: ORDER BY', (new QueryResultStreamProvider($sorted))->strategy());
    }

    public function testExplainRowsAreThePlanUntilAnalyzed(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());

        $plan = $provider->explainRows();
        $this->assertSame(['stream', 'where'], array_column($plan, 'phase'));
        $this->assertNull($plan[0]['rows_out']);
        // Reading without startAnalyze() measures nothing.
        iterator_to_array($provider->getStreamGenerator(null), false);
        $this->assertNull($provider->explainRows()[0]['rows_out']);
    }

    public function testStartAnalyzeMeasuresTheBodyWhenItIsRead(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());
        $provider->startAnalyze();
        $this->assertSame([], $provider->explainRows(), 'nothing is measured before the body runs');

        $rows = iterator_to_array($provider->getStreamGenerator(null), false);

        $measured = $provider->explainRows();
        $this->assertSame([3, 4], array_column($rows, 'id'));
        $this->assertSame(['stream', 'where'], array_column($measured, 'phase'));
        $this->assertSame(4, $measured[0]['rows_out']);
        $this->assertSame([4, 2], [$measured[1]['rows_in'], $measured[1]['rows_out']]);
    }

    public function testStartAnalyzeAfterTheBodyRanChangesNothing(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());
        iterator_to_array($provider->getStreamGenerator(null), false);

        $provider->startAnalyze();

        $this->assertNull($provider->explainRows()[0]['rows_out']);
    }

    public function testOpenIsNotSupported(): void
    {
        $this->expectException(InvalidFormatException::class);
        QueryResultStreamProvider::open('anything');
    }

    public function testStringIsNotSupported(): void
    {
        $this->expectException(InvalidFormatException::class);
        QueryResultStreamProvider::string('anything');
    }

    private function usersQuery(): \FQL\Interface\Query
    {
        return Provider::fromFileQuery(sprintf('json(%s).data.users', $this->usersJson))
            ->select('id', 'name')
            ->where('id', \FQL\Enum\Operator::GREATER_THAN, 2);
    }
}
