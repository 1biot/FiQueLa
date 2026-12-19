<?php

namespace Stream;

use FQL\Exception\InvalidArgumentException;
use FQL\Exception\InvalidFormatException;
use FQL\Results\PhaseTracker;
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

    public function testPlanRowsAreThePlanWhateverRan(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());

        $plan = $provider->planRows();
        $this->assertSame(['stream', 'where'], array_column($plan, 'phase'));
        $this->assertNull($plan[0]['rows_out']);

        iterator_to_array($provider->getStreamGenerator(null), false);
        $this->assertNull($provider->planRows()[0]['rows_out']);

        $provider->startAnalyze(new PhaseTracker());
        iterator_to_array($provider->getStreamGenerator(null), false);
        $this->assertNull($provider->planRows()[0]['rows_out'], 'a plan never shows a measurement');
        $provider->finishAnalyze();
    }

    public function testAnalyzeMeasuresTheBodyWhenItIsRead(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());
        $provider->startAnalyze(new PhaseTracker());

        $rows = iterator_to_array($provider->getStreamGenerator(null), false);
        $measured = $provider->finishAnalyze();

        $this->assertSame([3, 4], array_column($rows, 'id'));
        $this->assertSame(['stream', 'where'], array_column($measured, 'phase'));
        $this->assertSame(4, $measured[0]['rows_out']);
        $this->assertSame([4, 2], [$measured[1]['rows_in'], $measured[1]['rows_out']]);
        $this->assertNotNull($measured[0]['mem_peak_kb']);
    }

    public function testAnalyzeThatNeverReadTheBodyMeasuresNothing(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());
        $provider->startAnalyze(new PhaseTracker());

        $this->assertSame([], $provider->finishAnalyze());
    }

    public function testEveryAnalyzeRunsTheBodyAgain(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery(), replay: true);
        // A normal read keeps the rows for replay...
        iterator_to_array($provider->getStreamGenerator(null), false);

        // ...but ANALYZE runs the body under its own collector, twice in a row too.
        foreach ([1, 2] as $run) {
            $provider->startAnalyze(new PhaseTracker());
            iterator_to_array($provider->getStreamGenerator(null), false);
            $measured = $provider->finishAnalyze();
            $this->assertSame(4, $measured[0]['rows_out'], "run $run");
        }

        // After the run nothing of it stays: finishing again has nothing to report,
        // and a normal read still returns the rows.
        $this->assertSame([], $provider->finishAnalyze());
        $this->assertSame([3, 4], array_column(iterator_to_array($provider->getStreamGenerator(null), false), 'id'));
    }

    public function testCollectProvidersVisitsEachProviderOnce(): void
    {
        $provider = new QueryResultStreamProvider($this->usersQuery());
        $seen = [];
        $found = [];
        $provider->collectProviders($seen, $found);
        $provider->collectProviders($seen, $found);

        $this->assertSame([$provider], $found);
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
