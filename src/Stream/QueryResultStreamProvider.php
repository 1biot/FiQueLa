<?php

namespace FQL\Stream;

use FQL\Exception;
use FQL\Interface;
use FQL\Results\InMemory;
use FQL\Results\ResultsProvider;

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
 * @phpstan-import-type StreamProviderArrayIterator from ArrayStreamProvider
 */
final class QueryResultStreamProvider extends AbstractStream
{
    private ?ResultsProvider $results = null;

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

    private function results(): ResultsProvider
    {
        if ($this->results === null) {
            $results = $this->source->execute();
            $this->results = $this->replay && !$results instanceof InMemory
                ? InMemory::fromRows($results->getIterator())
                : $results;
        }
        return $this->results;
    }
}
