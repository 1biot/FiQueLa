<?php

namespace FQL\Stream;

use FQL\Exception;
use FQL\Interface;
use FQL\Query\Query;
use FQL\Results\ExplainCollector;
use FQL\Results\InMemory;
use FQL\Results\MemoryTracker;
use FQL\Results\ResultsProvider;
use FQL\Results\Stream;

/**
 * Lazy stream over the result of another Query — the source of a Query that
 * reads from a Common Table Expression (`WITH name AS (...) SELECT ... FROM name`).
 *
 * Nothing runs until the stream is read. The wrapped Query is then executed
 * once and its result is kept:
 *
 *  - a body without JOIN or ORDER BY returns {@see \FQL\Results\Stream}; every
 *    read pulls its rows from the source file one at a time,
 *  - a body with JOIN or ORDER BY returns {@see InMemory}; every read (a second
 *    reference to the same CTE, too) replays those rows.
 *
 * With `$replay` (a CTE referenced more than once) a streamed result is
 * collected by {@see InMemory::fromRows()} on the first read — serialized, in
 * memory up to 8 MB and in a temporary file past it — and every read replays
 * it, so the source file is parsed once however many references read it.
 *
 * The optional `$sourceLabel` names the stream in {@see provideSource()}, so
 * {@see \FQL\Query\Query::__toString()} renders `FROM <cte name>`.
 *
 * EXPLAIN shows the body as a block of its own ({@see explainRows()}): its plan,
 * or — after {@see startAnalyze()} — the phases measured while the outer query
 * read it.
 *
 * @phpstan-import-type StreamProviderArrayIterator from ArrayStreamProvider
 * @phpstan-import-type ExplainResultArray from \FQL\Traits\Explain
 */
final class QueryResultStreamProvider extends AbstractStream
{
    private ?ResultsProvider $results = null;

    /** Set by {@see startAnalyze()}: the body runs with it and fills it. */
    private ?ExplainCollector $collector = null;

    public function __construct(
        private readonly Interface\Query $source,
        private readonly ?string $sourceLabel = null,
        private readonly bool $replay = false
    ) {
    }

    /**
     * @throws Exception\InvalidFormatException
     */
    public static function open(string $path): Interface\Stream
    {
        throw new Exception\InvalidFormatException('QueryResultStreamProvider does not support open()');
    }

    /**
     * @throws Exception\InvalidFormatException
     */
    public static function string(string $data): Interface\Stream
    {
        throw new Exception\InvalidFormatException('QueryResultStreamProvider does not support string()');
    }

    /**
     * Reads every row into an array — only for a path inside the rows
     * (`FROM *.items`), which needs the whole result to navigate.
     *
     * @return StreamProviderArrayIterator
     * @throws Exception\InvalidArgumentException
     */
    public function getStream(?string $query): \ArrayIterator
    {
        /** @var StreamProviderArrayIterator $rows */
        $rows = new \ArrayIterator(iterator_to_array($this->results()->getIterator(), false));
        return (new ResultStreamProvider($rows))->getStream($query);
    }

    /**
     * @throws Exception\InvalidArgumentException
     */
    public function getStreamGenerator(?string $query): \Generator
    {
        if ($query !== null && $query !== '' && $query !== Interface\Query::FROM_ALL) {
            yield from $this->getStream($query);
            return;
        }

        // Values only: the keys of a UNION result restart from 0 in every branch.
        foreach ($this->results()->getIterator() as $row) {
            yield $row;
        }
    }

    public function provideSource(): string
    {
        return $this->sourceLabel ?? 'results(query)';
    }

    /**
     * Measures the body when it runs: EXPLAIN ANALYZE calls this before the outer
     * query reads anything, then takes the measured phases from {@see explainRows()}.
     */
    public function startAnalyze(?MemoryTracker $tracker = null): void
    {
        if ($this->results !== null || $this->collector !== null) {
            return;
        }
        $this->collector = new ExplainCollector();
        if ($tracker !== null) {
            // Shared with the outer query, so memory is charged once.
            $this->collector->setTracker($tracker);
        }
        foreach ($this->nestedProviders() as $nested) {
            $nested->startAnalyze($tracker);
        }
    }

    /**
     * The body's EXPLAIN rows: measured ones after {@see startAnalyze()} and a run,
     * its plan otherwise.
     *
     * @return array<int, ExplainResultArray>
     */
    public function explainRows(): array
    {
        if ($this->collector !== null) {
            return $this->collector->finalize();
        }
        return $this->bodyResult()?->explainOwnPlan() ?? [];
    }

    /**
     * How the outer query gets the rows: streamed, kept in memory by the body
     * itself (JOIN, ORDER BY) or collected once and replayed.
     */
    public function strategy(): string
    {
        $body = $this->bodyResult();
        if ($this->replay) {
            return 'collected once, replayed';
        }
        if ($body !== null && ($body->hasJoin() || $body->isSortable())) {
            $why = array_keys(array_filter(['JOIN' => $body->hasJoin(), 'ORDER BY' => $body->isSortable()]));
            return 'in memory: ' . implode(', ', $why);
        }
        return 'streamed';
    }

    /**
     * CTEs the body itself reads (`WITH a AS (...), b AS (SELECT ... FROM a)`).
     *
     * @return QueryResultStreamProvider[]
     */
    public function nestedProviders(): array
    {
        return $this->bodyResult()?->cteProviders() ?? [];
    }

    private function bodyResult(): ?Stream
    {
        return $this->source instanceof Query ? $this->source->createResult() : null;
    }

    private function results(): ResultsProvider
    {
        if ($this->results !== null) {
            return $this->results;
        }

        $body = $this->collector !== null ? $this->bodyResult() : null;
        if ($body !== null && $this->collector !== null) {
            // Run the body's own pipeline so its phases land in the collector.
            $body->setCollector($this->collector);
            $results = $body->hasJoin() || $body->isSortable() ? InMemory::fromRows($body->getIterator()) : $body;
        } else {
            $results = $this->source->execute();
        }

        $this->results = $this->replay && !$results instanceof InMemory
            ? InMemory::fromRows($results->getIterator())
            : $results;
        return $this->results;
    }
}
