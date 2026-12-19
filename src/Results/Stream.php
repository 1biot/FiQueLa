<?php

namespace FQL\Results;

use FQL\Conditions\BaseConditionGroup;
use FQL\Conditions\Condition;
use FQL\Enum;
use FQL\Exception;
use FQL\Interface\Aggregable;
use FQL\Interface\JoinHashmap;
use FQL\Interface\Query;
use FQL\Query\FileQuery;
use FQL\Stream\Csv;
use FQL\Stream\Json;
use FQL\Stream\JsonStream;
use FQL\Stream\Neon;
use FQL\Stream\QueryResultStreamProvider;
use FQL\Stream\Xml;
use FQL\Stream\Yaml;
use FQL\Traits;
use FQL\Utils\InMemoryHashmap;

/**
 * @phpstan-type StreamProviderArrayIteratorValue array<int|string, array<int|string, mixed>|scalar|null>
 * @codingStandardsIgnoreStart
 * @phpstan-type StreamProviderArrayIterator \ArrayIterator<int|string, StreamProviderArrayIteratorValue>|\ArrayIterator<int, StreamProviderArrayIteratorValue>|\ArrayIterator<string, StreamProviderArrayIteratorValue>
 * @codingStandardsIgnoreEnd
 *
 * @phpstan-import-type JoinAbleArray from Traits\Joinable
 * @phpstan-import-type SelectedField from Traits\Select
 * @phpstan-import-type AggregateSpec from Traits\Select
 * @phpstan-import-type ExplainResultArray from Traits\Explain
 */
class Stream extends ResultsProvider implements Aggregable
{
    use Traits\Helpers\EnhancedNestedArrayAccessor;
    use Traits\Helpers\StringOperations;

    /**
     * Bytes of serialized rows an unbounded ORDER BY keeps in memory before its
     * temporary stream moves to a file in the system temp directory.
     */
    private const SORT_BUFFER_MEMORY = 8 * 1024 * 1024;

    /** Serialized rows are written to the temporary stream in chunks of this size. */
    private const SORT_WRITE_CHUNK = 65536;

    /** Hashmap entry of all right rows of a join without an equality between the sides. */
    private const JOIN_ALL_ROWS = '*';

    /** Hashmap entry of the right rows whose key cannot match (NULL), kept for RIGHT and FULL JOIN. */
    private const JOIN_NO_KEY = "\0";

    /**
     * Hashmap entry of the right rows whose key values cannot be stored under one key
     * (with `=`, `false` equals 0 and an empty array), as [number, row, values].
     */
    private const JOIN_LOOSE = "\1";

    /**
     * Prefix of the hashmap entries that list such rows again under each key they can
     * match: a left row with that key compares them.
     */
    private const JOIN_LISTED = "\2";

    /**
     * Hashmap entry that lists again the right rows whose key values can match any key
     * (with `=`, `true`): every left row compares them.
     */
    private const JOIN_ANY = "\3";

    /** @var array<string, float|null> */
    private array $avgCache = [];

    /** @var array<string, float> */
    private array $sumCache = [];

    /** @var array<string, float|null> */
    private array $minCache = [];

    /** @var array<string, float|null> */
    private array $maxCache = [];

    private ?int $innerCounter = null;


    /**
     * @implements \FQL\Interface\Stream<Xml|Json|JsonStream|Yaml|Neon|Csv>
     * @param array<string, SelectedField> $selectedFields
     * @param string[] $excludedFields
     * @param JoinAbleArray[] $joins
     * @param array<int, \FQL\Sql\Ast\Expression\ExpressionNode> $groupByFields
     * @param array<int, array{expression: \FQL\Sql\Ast\Expression\ExpressionNode, sort: Enum\Sort}> $orderings
     */
    public function __construct(
        private readonly \FQL\Interface\Stream $stream,
        private readonly bool $distinct,
        private readonly array $selectedFields,
        private readonly array $excludedFields,
        private readonly string $from,
        private readonly BaseConditionGroup $where,
        private readonly BaseConditionGroup $havings,
        private readonly array $joins,
        private readonly array $groupByFields,
        private readonly array $orderings,
        private readonly int|null $limit,
        private readonly int|null $offset,
        private readonly ?FileQuery $into = null,
        private JoinHashMap $joinHashMap = new InMemoryHashmap(),
        /** @var array<int, array{type: string, query: Query}> */
        private readonly array $unions = [],
        private ?ExplainCollector $collector = null,
        private readonly ?string $fromAlias = null,
    ) {
        $this->validateJoinAliases();
        $this->groupByExpressions = $this->resolveGroupByAliases();
        $this->whereEvaluated = $this->guardWhereAliases();
        [$this->hiddenAggregates, $this->hiddenAggregateAliases] = $this->collectHiddenAggregates();
        $this->hiddenKeys = array_keys($this->hiddenAggregates + $this->hiddenAggregateAliases);
        $this->validateDistinctOrderings();
    }

    /**
     * Aggregates written inside an expression – in SELECT (`ROUND(AVG(price), 2)`),
     * HAVING (`COUNT(*) > 1`) or ORDER BY (`MAX(price)`) – keyed by their hidden key.
     * The grouping phase computes them with the SELECT aggregates and keeps them in
     * the group's row until the output.
     *
     * @var array<string, AggregateSpec>
     */
    private readonly array $hiddenAggregates;

    /**
     * Hidden aggregates the SELECT already computes (`HAVING COUNT(id) > 0` next to
     * `COUNT(id) AS n`): hidden key => SELECT field whose value it takes, without an
     * accumulator of its own.
     *
     * @var array<string, string>
     */
    private readonly array $hiddenAggregateAliases;

    /** @var list<string> every hidden key of a group's row, removed before output */
    private readonly array $hiddenKeys;

    /** @var array<int, \FQL\Sql\Ast\Expression\ExpressionNode> GROUP BY with SELECT aliases resolved */
    private readonly array $groupByExpressions;

    /** WHERE as it is evaluated: conditions naming a SELECT alias are guarded ({@see guardWhereAliases()}) */
    private readonly \FQL\Conditions\GroupCondition $whereEvaluated;

    private string $collectorPrefix = '';

    public function setCollector(ExplainCollector $collector, string $prefix = ''): void
    {
        $this->collector = $collector;
        $this->collectorPrefix = $prefix;
    }

    private function prefixPhase(string $phase): string
    {
        return $this->collectorPrefix !== ''
            ? $this->collectorPrefix . '_' . $phase
            : $phase;
    }

    public function setJoinHashMap(JoinHashMap $joinHashMap): void
    {
        $this->joinHashMap = $joinHashMap;
    }

    /**
     * @return \Generator<StreamProviderArrayIteratorValue>
     * @throws Exception\InvalidArgumentException
     * @throws Exception\UnableOpenFileException
     */
    public function getIterator(): \Traversable
    {
        yield from $this->buildStream();
    }

    public function count(): int
    {
        if ($this->innerCounter === null) {
            $this->innerCounter = parent::count();
        }
        return $this->innerCounter;
    }

    public function avg(string $key, int $decimalPlaces = 2): ?float
    {
        if (!array_key_exists($key, $this->avgCache)) {
            $this->avgCache[$key] = $this->average($key);
        }
        $average = $this->avgCache[$key];
        return $average === null ? null : round($average, $decimalPlaces);
    }

    public function sum(string $key): float
    {
        if (!isset($this->sumCache[$key])) {
            $this->sumCache[$key] = parent::sum($key);
        }
        return $this->sumCache[$key];
    }

    public function min(string $key): ?float
    {
        if (!array_key_exists($key, $this->minCache)) {
            $this->minCache[$key] = parent::min($key);
        }
        return $this->minCache[$key];
    }

    public function max(string $key): ?float
    {
        if (!array_key_exists($key, $this->maxCache)) {
            $this->maxCache[$key] = parent::max($key);
        }
        return $this->maxCache[$key];
    }

    /**
     * @return array<int, ExplainResultArray>
     */
    public function explain(bool $analyze = false): array
    {
        $providers = $this->cteProviders();
        if (!$analyze) {
            // A plan: nothing runs and nothing is measured, whatever ran before.
            return array_merge($this->cteBlocks($providers, null), $this->explainOwnPlan());
        }

        // ANALYZE: one tracker for the query and every CTE body, JOINed table and
        // UNION branch it runs. It resets PHP's memory peak and measures from the
        // memory in use now (see PhaseTracker). Each run measures afresh: a CTE body
        // runs again under this run's collector, and is detached when the run ends,
        // also when it fails or stops early.
        $tracker = new PhaseTracker();
        $measured = null;
        foreach ($providers as $provider) {
            $provider->startAnalyze($tracker);
        }
        try {
            $this->collector = new ExplainCollector();
            $this->collector->setTracker($tracker);
            if ($this->hasInto()) {
                $into = $this->getInto();
                if ($into !== null) {
                    $this->into($into);
                }
            } else {
                foreach ($this->buildStream() as $_) {
                    // consume all rows so collector can gather metrics
                }
            }
            $own = $this->collector->finalize();
            $measured = [];
            foreach ($providers as $provider) {
                $measured[spl_object_id($provider)] = $provider->finishAnalyze();
            }
        } finally {
            $this->collector = null;
            if ($measured === null) {
                foreach ($providers as $provider) {
                    $provider->finishAnalyze();
                }
            }
        }

        return ExplainCollector::withDurations(array_merge($this->cteBlocks($providers, $measured), $own));
    }

    /**
     * Every CTE this query reads — from FROM, a JOIN or a UNION branch, in that
     * order, and the CTEs those read — each once, a CTE before the ones that read it. A CTE is
     * known by its provider, not its name: a WITH nested in a UNION branch may
     * reuse a name.
     *
     * @internal
     * @return QueryResultStreamProvider[]
     */
    public function cteProviders(): array
    {
        $seen = [];
        $found = [];
        $this->collectCteProviders($seen, $found);
        return $found;
    }

    /**
     * Adds the CTEs this query reads to `$found`, each after the ones it reads,
     * skipping every provider already in `$seen`, so a CTE several others read
     * is looked into once.
     *
     * @internal
     * @param array<int, true> $seen providers visited, by object id
     * @param QueryResultStreamProvider[] $found
     */
    public function collectCteProviders(array &$seen, array &$found): void
    {
        if ($this->stream instanceof QueryResultStreamProvider) {
            $this->stream->collectProviders($seen, $found);
        }
        foreach ($this->joins as $join) {
            if ($join['table'] instanceof \FQL\Query\Query) {
                $join['table']->createResult()->collectCteProviders($seen, $found);
            }
        }
        foreach ($this->unions as $union) {
            if ($union['query'] instanceof \FQL\Query\Query) {
                $union['query']->createResult()->collectCteProviders($seen, $found);
            }
        }
    }

    /**
     * The plan of this query alone, without the blocks of the CTEs it reads.
     *
     * @internal
     * @return array<int, ExplainResultArray>
     */
    public function explainOwnPlan(): array
    {
        $joinNotes = [];
        foreach ($this->joins as $i => $join) {
            $joinNotes[] = $this->getJoinNote($join, $i);
        }

        return (new ExplainCollector())->buildPlan(
            streamNote: $this->getStreamNote(),
            hasJoin: $this->hasJoin(),
            joinNotes: $joinNotes,
            hasWhere: $this->hasWhereConditions(),
            whereNote: $this->getWhereNote(),
            isGroupable: $this->isGroupable(),
            groupNote: $this->getGroupNote(),
            hasHaving: $this->hasHavingConditions(),
            havingNote: $this->getHavingNote(),
            isSortable: $this->isSortable(),
            sortNote: $this->getSortNote(),
            isLimitable: $this->isLimitable(),
            limitNote: $this->getLimitNote($this->isLimitAppliedInStream()),
            unions: $this->unions,
            into: $this->getInto()
        );
    }

    /**
     * The CTE this query reads from FROM, if any.
     *
     * @internal
     */
    public function readsCte(): ?QueryResultStreamProvider
    {
        return $this->stream instanceof QueryResultStreamProvider ? $this->stream : null;
    }

    /**
     * The block of every CTE body, each phase named `<cte>.<phase>`: what this run
     * measured, or the body's plan (with no measurements) for a plain EXPLAIN and
     * for a body this run never read.
     *
     * @param QueryResultStreamProvider[] $providers
     * @param array<int, array<int, ExplainResultArray>>|null $measured by provider object id
     * @return array<int, ExplainResultArray>
     */
    private function cteBlocks(array $providers, ?array $measured): array
    {
        $rows = [];
        foreach ($providers as $provider) {
            $block = $measured[spl_object_id($provider)] ?? [];
            if ($block === []) {
                $block = $provider->planRows();
            }
            foreach ($block as $row) {
                $row['phase'] = $provider->provideSource() . '.' . $row['phase'];
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * @throws Exception\FileQueryException
     * @throws Exception\InvalidFormatException
     * @throws Exception\InvalidArgumentException
     */
    public function into(FileQuery|string $fileQuery): ?FileQuery
    {
        if ($this->collector === null) {
            return parent::into($fileQuery);
        }

        if (is_string($fileQuery)) {
            $fileQuery = new FileQuery($fileQuery);
        }

        if ($fileQuery->file === null) {
            throw new Exception\InvalidArgumentException('Missing target file in INTO file query.');
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'fql_into_');
        if ($tempFile === false) {
            throw new Exception\InvalidArgumentException('Unable to create temporary file for INTO analyze.');
        }

        if (file_exists($tempFile)) {
            unlink($tempFile);
        }

        $targetFileQuery = $fileQuery;
        $phaseFileQuery = $fileQuery->withFile($tempFile);
        $startedAt = MonotonicClock::seconds();
        $writeException = null;
        $cell = new PhaseCell();
        $tracker = $this->collector->tracker();

        try {
            // The rows are read inside the write; their phases enter on top of INTO.
            $tracker?->enter($cell);
            parent::into($phaseFileQuery);
        } catch (\Throwable $e) {
            $writeException = $e;
        } finally {
            $tracker?->leave($cell);
            $intoIdx = $this->collector->addPhase(
                'into',
                sprintf('write to %s', $targetFileQuery),
                true
            );
            if ($tracker !== null) {
                $this->collector->attachCell($intoIdx, $cell);
            }

            $elapsedMs = (MonotonicClock::seconds() - $startedAt) * 1000;
            $this->collector->addTime($intoIdx, $elapsedMs);
            $this->collector->setIncrementIn($intoIdx, $this->getLastIntoWriteCount());
            $this->collector->setIncrementOut($intoIdx, $this->getLastIntoWriteCount());

            if (file_exists($tempFile)) {
                unlink($tempFile);
            }

            if ($writeException !== null) {
                throw $writeException;
            }
        }

        return null;
    }

    private function hasInto(): bool
    {
        return $this->into !== null;
    }

    private function getInto(): ?FileQuery
    {
        return $this->into;
    }

    /**
     * @return \Traversable<StreamProviderArrayIteratorValue>
     */
    private function applyStreamSource(?int $streamIdx = null): \Traversable
    {
        $streamSource = $this->from === Query::SELECT_ALL
            ? null
            : $this->from;

        if ($streamIdx === null) {
            return $this->wrapWithFromAlias($this->stream->getStreamGenerator($streamSource));
        }

        return $this->applyStreamSourceInstrumented($streamSource, $streamIdx);
    }

    /**
     * @return \Generator<StreamProviderArrayIteratorValue>
     */
    private function applyStreamSourceInstrumented(?string $streamSource, int $streamIdx): \Traversable
    {
        assert($this->collector !== null);
        $this->collector->startTimer($streamIdx);

        $source = $this->wrapWithFromAlias($this->stream->getStreamGenerator($streamSource));
        foreach ($this->measurePhase($source, $streamIdx) as $item) {
            $this->collector->incrementOut($streamIdx);
            yield $item;
        }

        $this->collector->stopTimer($streamIdx);
    }

    /**
     * Wraps stream items with FROM alias namespace when alias is set.
     * @param \Traversable<StreamProviderArrayIteratorValue> $stream
     * @return \Traversable<StreamProviderArrayIteratorValue>
     */
    private function wrapWithFromAlias(\Traversable $stream): \Traversable
    {
        if ($this->fromAlias === null) {
            return $stream;
        }

        $alias = $this->fromAlias;
        return (function () use ($stream, $alias) {
            foreach ($stream as $item) {
                if (array_key_exists($alias, $item)) {
                    throw new Exception\AliasException(sprintf(
                        'FROM alias "%s" is also a field of the source; choose another alias',
                        $alias
                    ));
                }
                /** @var StreamProviderArrayIteratorValue $wrapped */
                $wrapped = [$alias => $item] + $item;
                yield $wrapped;
            }
        })();
    }


    private function hasWhereConditions(): bool
    {
        return count($this->where) > 0;
    }

    private function hasHavingConditions(): bool
    {
        return count($this->havings) > 0;
    }

    private function isLimitAppliedInStream(): bool
    {
        return $this->isLimitable() && !$this->isSortable();
    }

    private function getStreamNote(): string
    {
        if ($this->stream instanceof QueryResultStreamProvider) {
            return sprintf('read CTE %s (%s)', $this->stream->provideSource(), $this->stream->strategy());
        }

        $source = $this->stream->provideSource();
        if ($this->from === Query::SELECT_ALL || $this->from === '') {
            return sprintf('read source %s', $source);
        }

        return sprintf('read source %s.%s', $source, $this->from);
    }

    /**
     * @param JoinAbleArray $join
     */
    private function getJoinNote(array $join, int $index): string
    {
        $aliasNote = ' AS ' . $join['alias'];
        $condition = JoinCondition::render($join['condition']);
        $cte = $join['table'] instanceof \FQL\Query\Query ? $join['table']->createResult()->readsCte() : null;
        $source = $cte !== null
            ? sprintf('CTE %s, %s', $cte->provideSource(), $cte->strategy())
            : (string) $join['table']->provideFileQuery();
        $note = sprintf('%s%s ON %s (%s)', $join['type']->value, $aliasNote, $condition, $source);

        if ($join['condition'] !== null && !$this->joinCondition($index)->hasKeys()) {
            $note .= ', every pair of rows compared';
        }

        return $note;
    }

    private function getWhereNote(): string
    {
        return 'filtered (where)';
    }

    private function getHavingNote(): string
    {
        return 'filtered (having)';
    }

    private function getGroupNote(): string
    {
        if ($this->groupByFields !== []) {
            $compiler = new \FQL\Sql\Builder\ExpressionCompiler();
            $labels = array_map(
                static fn (\FQL\Sql\Ast\Expression\ExpressionNode $f): string => $compiler->renderExpression($f),
                $this->groupByFields
            );
            return sprintf('group by %s', implode(', ', $labels));
        }

        return 'aggregate';
    }

    private function getSortNote(): string
    {
        if ($this->orderings === []) {
            return 'order by';
        }

        $compiler = new \FQL\Sql\Builder\ExpressionCompiler();
        $parts = [];
        foreach ($this->orderings as $entry) {
            $parts[] = sprintf('%s %s', $compiler->renderExpression($entry['expression']), $entry['sort']->value);
        }

        return sprintf('order by %s', implode(', ', $parts));
    }

    private function getLimitNote(bool $streamLimit): string
    {
        $parts = [];
        if ($this->offset !== null) {
            $parts[] = sprintf('offset %d', $this->offset);
        }
        if ($this->limit !== null) {
            $parts[] = sprintf('limit %d', $this->limit);
        }

        if ($parts === []) {
            $parts[] = 'limit';
        }

        $note = implode(', ', $parts);
        return $streamLimit ? $note . ' (stream)' : $note;
    }



    /**
     * Applies all defined joins to the dataset.
     * @param \Traversable<StreamProviderArrayIteratorValue> $data The primary data to join.
     * @param int[] $joinIndices Pre-allocated collector indices for each join.
     * @return \Traversable<StreamProviderArrayIteratorValue> The joined dataset.
     */
    private function applyJoins(\Traversable $data, array $joinIndices = []): \Traversable
    {
        foreach ($this->joins as $i => $join) {
            $data = $this->applyJoinInstrumented($data, $i, $joinIndices[$i] ?? null);
        }
        return $data;
    }

    /**
     * Wraps applyJoin with collector instrumentation.
     * @param \Traversable<StreamProviderArrayIteratorValue> $leftData
     * @param int $index Index of the join in the query.
     * @param int|null $joinIdx Pre-allocated collector index for this join phase.
     * @return \Traversable<StreamProviderArrayIteratorValue>
     */
    private function applyJoinInstrumented(\Traversable $leftData, int $index, ?int $joinIdx = null): \Traversable
    {
        if ($this->collector === null || $joinIdx === null) {
            yield from $this->applyJoin($leftData, $index);
            return;
        }

        $this->collector->startTimer($joinIdx);

        // Count input rows
        $c = $this->collector;
        $countedInput = (function () use ($leftData, $joinIdx, $c): \Generator {
            foreach ($leftData as $item) {
                $c->incrementIn($joinIdx);
                yield $item;
            }
        })();

        foreach ($this->measurePhase($this->applyJoin($countedInput, $index), $joinIdx) as $item) {
            $this->collector->incrementOut($joinIdx);
            yield $item;
        }

        $this->collector->stopTimer($joinIdx);
    }

    /**
     * Applies one join to the rows of the tables before it.
     *
     * The joined (right) table is read whole into a hashmap, keyed by the values of the
     * equalities in ON between the two sides ({@see JoinCondition}); without any, all
     * its rows share one entry and every left row is compared with each of them. The
     * left rows stream through: each yields a row per matching right row, the right
     * row under the join alias. LEFT and FULL JOIN yield a left row without a match
     * with NULL columns of the right table; RIGHT and FULL JOIN yield the right rows
     * no left row matched at the end, with NULL columns of the tables before the join.
     *
     * @param \Traversable<StreamProviderArrayIteratorValue> $leftData The left dataset.
     * @param int $index Index of the join in the query.
     * @return \Traversable<StreamProviderArrayIteratorValue> The resulting dataset after the join.
     * @throws Exception\JoinException without an ON condition, or when the alias is a field of the left rows
     */
    private function applyJoin(\Traversable $leftData, int $index): \Traversable
    {
        $join = $this->joins[$index];
        $alias = $join['alias'];
        $condition = $this->joinCondition($index);
        $keepUnmatchedLeft = $join['type'] === Enum\Join::LEFT || $join['type'] === Enum\Join::FULL;
        $keepUnmatchedRight = $join['type'] === Enum\Join::RIGHT || $join['type'] === Enum\Join::FULL;

        // Every join, and every pass over the stream, gets a hashmap of its own: a
        // shared one would mix the right tables of several joins and grow with each pass.
        $hashMap = clone $this->joinHashMap;
        $hashMap->clear();

        // The hashmap holds the right rows themselves; RIGHT and FULL JOIN wrap a row in
        // [number, row] to know which rows matched. A row whose key values cannot be
        // stored under one key waits apart with them, as [number, row, values], and is
        // listed again under the keys it can match.
        $wrap = $keepUnmatchedRight;
        $hasKeys = $condition->hasKeys();
        $hasListedRight = false;
        $hasAnyRight = false;
        /** @var array<int|string, mixed> $rightFields every field of the right rows */
        $rightFields = [];
        $rightIndex = 0;
        foreach ($join['table']->execute(self::class)->getIterator() as $rightRow) {
            if ($keepUnmatchedLeft) {
                $rightFields += $rightRow;
            }
            if (!$hasKeys) {
                $hashMap->set(self::JOIN_ALL_ROWS, $wrap ? [$rightIndex++, $rightRow] : $rightRow);
                continue;
            }

            $values = $condition->rightValues($rightRow);
            $key = $condition->hashKey($values);
            if (is_string($key)) {
                $hashMap->set($key, $wrap ? [$rightIndex++, $rightRow] : $rightRow);
            } elseif ($key === null) {
                // A key value NULL matches nothing; only RIGHT and FULL JOIN still need the row.
                if ($keepUnmatchedRight) {
                    $hashMap->set(self::JOIN_NO_KEY, [$rightIndex++, $rightRow]);
                }
            } else {
                $entry = [$rightIndex++, $rightRow, $values];
                $hashMap->set(self::JOIN_LOOSE, $entry);
                if ($key === false) {
                    $hashMap->set(self::JOIN_ANY, $entry);
                    $hasAnyRight = true;
                }
                foreach ($key === false ? [] : $key as $listed) {
                    $hashMap->set(self::JOIN_LISTED . $listed, $entry);
                    $hasListedRight = true;
                }
            }
        }
        unset($values);

        $nullRight = array_fill_keys(array_keys($rightFields), null);
        unset($rightFields);
        /** @var array<int, true> $matchedRight */
        $matchedRight = [];
        /** @var array<int|string, null> $nullLeft every field of the left rows, NULL */
        $nullLeft = [];

        foreach ($leftData as $leftRow) {
            if (array_key_exists($alias, $leftRow)) {
                throw new Exception\JoinException(sprintf(
                    'JOIN alias "%s" is also a field of the rows it joins to; choose another alias',
                    $alias
                ));
            }
            if ($keepUnmatchedRight) {
                foreach ($leftRow as $field => $_) {
                    $nullLeft[$field] = null;
                }
            }

            if (!$hasKeys) {
                $entries = $hashMap->get(self::JOIN_ALL_ROWS);
                $plain = !$wrap;
            } else {
                $leftValues = $condition->leftValues($leftRow);
                $key = $condition->hashKey($leftValues);
                if ($key === null) {
                    $entries = [];
                    $plain = true;
                } elseif (is_string($key) && !$hasListedRight && !$hasAnyRight) {
                    $entries = $hashMap->get($key);
                    $plain = !$wrap;
                } else {
                    $entries = $this->joinCandidates($hashMap, $condition, $leftValues, $key, $wrap);
                    $plain = false;
                }
            }

            $matched = false;
            foreach ($entries as $entry) {
                if ($plain) {
                    /** @var StreamProviderArrayIteratorValue $entry */
                    $entryIndex = null;
                    $rightRow = $entry;
                } else {
                    /** @var array{int|null, StreamProviderArrayIteratorValue} $entry */
                    [$entryIndex, $rightRow] = $entry;
                }
                $joinedRow = $leftRow;
                $joinedRow[$alias] = $rightRow;
                if (!$condition->residualMatches($joinedRow, $rightRow)) {
                    continue;
                }
                $matched = true;
                if ($entryIndex !== null) {
                    $matchedRight[$entryIndex] = true;
                }
                /** @var StreamProviderArrayIteratorValue $joinedRow */
                yield $joinedRow;
            }

            if (!$matched && $keepUnmatchedLeft) {
                $joinedRow = $leftRow;
                $joinedRow[$alias] = $nullRight;
                /** @var StreamProviderArrayIteratorValue $joinedRow */
                yield $joinedRow;
            }
        }

        if (!$keepUnmatchedRight) {
            return;
        }

        foreach ($hashMap->getAll() as $bucket => $entries) {
            if (self::isListingBucket((string) $bucket)) {
                continue;
            }
            /** @var array{int, StreamProviderArrayIteratorValue} $entry */
            foreach ($entries as $entry) {
                if (isset($matchedRight[$entry[0]])) {
                    continue;
                }
                $joinedRow = $nullLeft;
                $joinedRow[$alias] = $entry[1];
                /** @var StreamProviderArrayIteratorValue $joinedRow */
                yield $joinedRow;
            }
        }
    }

    /**
     * The right rows a left row is compared with when the hashmap alone cannot decide,
     * as [number, row], number null when the rows are not numbered:
     *  - a key: the rows stored under it, and the rows without a key of their own that
     *    are listed under it or can match any key, whose key values match;
     *  - a list of keys: the rows stored under them, and every row without a key of
     *    its own, whose key values match;
     *  - false: every right row whose key values match.
     *
     * @param list<mixed> $leftValues
     * @param string|list<string>|false $key
     * @return list<array{int|null, StreamProviderArrayIteratorValue}>
     */
    private function joinCandidates(
        JoinHashmap $hashMap,
        JoinCondition $condition,
        array $leftValues,
        string|array|false $key,
        bool $wrap
    ): array {
        $candidates = [];
        if (is_string($key)) {
            foreach ($hashMap->get($key) as $entry) {
                $candidates[] = $wrap ? $entry : [null, $entry];
            }
            foreach ([self::JOIN_LISTED . $key, self::JOIN_ANY] as $bucket) {
                /** @var array{int, StreamProviderArrayIteratorValue, list<mixed>} $entry */
                foreach ($hashMap->get($bucket) as $entry) {
                    if ($condition->keysMatch($leftValues, $entry[2])) {
                        $candidates[] = [$entry[0], $entry[1]];
                    }
                }
            }
            /** @var list<array{int|null, StreamProviderArrayIteratorValue}> $candidates */
            return $candidates;
        }

        if ($key === false) {
            $buckets = $hashMap->getAll();
        } else {
            $buckets = [self::JOIN_LOOSE => $hashMap->get(self::JOIN_LOOSE)];
            foreach ($key as $listed) {
                $buckets[$listed] = $hashMap->get($listed);
            }
        }

        foreach ($buckets as $bucket => $entries) {
            $bucket = (string) $bucket;
            if ($bucket === self::JOIN_NO_KEY || self::isListingBucket($bucket)) {
                continue;
            }
            $loose = $bucket === self::JOIN_LOOSE;
            foreach ($entries as $entry) {
                if ($loose) {
                    /** @var array{int, StreamProviderArrayIteratorValue, list<mixed>} $entry */
                    [$entryIndex, $rightRow, $rightValues] = $entry;
                } else {
                    /** @var array{int|null, StreamProviderArrayIteratorValue} $pair */
                    $pair = $wrap ? $entry : [null, $entry];
                    [$entryIndex, $rightRow] = $pair;
                    $rightValues = $condition->rightValues($rightRow);
                }
                if ($condition->keysMatch($leftValues, $rightValues)) {
                    $candidates[] = [$entryIndex, $rightRow];
                }
            }
        }

        /** @var list<array{int|null, StreamProviderArrayIteratorValue}> $candidates */
        return $candidates;
    }

    /**
     * Whether a hashmap entry only lists again rows stored under {@see JOIN_LOOSE}.
     */
    private static function isListingBucket(string $bucket): bool
    {
        return $bucket === self::JOIN_ANY || str_starts_with($bucket, self::JOIN_LISTED);
    }

    /** @var array<int, JoinCondition> by index of the join */
    private array $joinConditions = [];

    /**
     * The ON condition of a join, split for the hash join.
     *
     * @throws Exception\JoinException when the join has no ON condition
     */
    private function joinCondition(int $index): JoinCondition
    {
        if (isset($this->joinConditions[$index])) {
            return $this->joinConditions[$index];
        }

        $join = $this->joins[$index];
        if ($join['condition'] === null) {
            throw new Exception\JoinException(sprintf(
                'JOIN AS %s has no ON condition. Add one with ->on()',
                $join['alias']
            ));
        }

        $leftAliases = $this->fromAlias !== null ? [$this->fromAlias] : [];
        foreach (array_slice($this->joins, 0, $index) as $earlier) {
            $leftAliases[] = $earlier['alias'];
        }

        return $this->joinConditions[$index] = new JoinCondition(
            $join['condition'],
            $join['alias'],
            $leftAliases,
            $this->expressionEvaluator()
        );
    }

    /**
     * Every JOIN needs an alias of its own, other than the FROM alias: a second one
     * would overwrite the columns of the first in the joined row.
     *
     * @throws Exception\AliasException
     */
    private function validateJoinAliases(): void
    {
        $seen = $this->fromAlias !== null ? [$this->fromAlias => 'FROM'] : [];
        foreach ($this->joins as $join) {
            $alias = $join['alias'];
            if ($alias === '') {
                throw new Exception\AliasException('JOIN alias cannot be empty');
            }
            if (isset($seen[$alias])) {
                throw new Exception\AliasException(sprintf(
                    'Alias "%s" is used by %s; every source needs an alias of its own',
                    $alias,
                    $seen[$alias] === 'FROM' ? 'FROM and by a JOIN' : 'two JOINs'
                ));
            }
            $seen[$alias] = 'JOIN';
        }
    }

    /**
     * @implements \Traversable<StreamProviderArrayIteratorValue>
     * @return \Generator<StreamProviderArrayIteratorValue>
     * @throws Exception\InvalidArgumentException
     */
    private function buildStream(): \Traversable
    {
        $c = $this->collector;
        $applyLimitAtStream = $this->isLimitable() && !$this->isSortable();

        // Pre-register all phases eagerly in logical order
        $streamIdx = $c?->addPhase($this->prefixPhase('stream'), $this->getStreamNote(), false);

        /** @var int[] $joinIndices */
        $joinIndices = [];
        if ($c !== null && $this->hasJoin()) {
            foreach ($this->joins as $i => $join) {
                $joinIndices[] = $c->addPhase($this->prefixPhase('join'), $this->getJoinNote($join, $i), true);
            }
        }

        $whereIdx = ($c !== null && $this->hasWhereConditions())
            ? $c->addPhase($this->prefixPhase('where'), $this->getWhereNote(), true)
            : null;

        $groupIdx = ($c !== null && $this->isGroupable())
            ? $c->addPhase($this->prefixPhase('group'), $this->getGroupNote(), true)
            : null;

        $havingIdx = ($c !== null && $this->hasHavingConditions())
            ? $c->addPhase($this->prefixPhase('having'), $this->getHavingNote(), true)
            : null;

        $sortIdx = ($c !== null && $this->isSortable())
            ? $c->addPhase($this->prefixPhase('sort'), $this->getSortNote(), true)
            : null;

        $limitIdx = ($c !== null && $this->isLimitable())
            ? $c->addPhase($this->prefixPhase('limit'), $this->getLimitNote($applyLimitAtStream), true)
            : null;

        // Build generator chain
        $stream = $this->hasJoin()
            ? $this->applyJoins($this->applyStreamSource($streamIdx), $joinIndices)
            : $this->applyStreamSource($streamIdx);

        if ($this->isGroupable()) {
            if (!$this->isSortable()) {
                return yield from $this->applyUnions(
                    $this->applyGrouping($stream, $whereIdx, $groupIdx, $havingIdx, $limitIdx)
                );
            }

            $stream = $this->applyGrouping($stream, $whereIdx, $groupIdx, $havingIdx, null);
        } else {
            $stream = $this->applyBaseStream(
                $stream,
                $whereIdx,
                $havingIdx,
                $applyLimitAtStream ? $limitIdx : null
            );
        }

        if (!$this->isSortable()) {
            return yield from $this->applyUnions($stream);
        } elseif (!$this->isLimitable()) {
            return yield from $this->applyUnions($this->applySorting($stream, $sortIdx));
        }

        // OFFSET is applied in applyLimit() only. The sort knows that the first
        // OFFSET rows will be dropped and passes them on without restoring them.
        return yield from $this->applyUnions(
            $this->applyLimit($this->applySorting($stream, $sortIdx, $this->offset ?? 0), $limitIdx)
        );
    }

    /**
     * @param \Traversable<StreamProviderArrayIteratorValue> $stream
     * @return \Generator<StreamProviderArrayIteratorValue>
     */
    private function applyUnions(\Traversable $stream): \Traversable
    {
        // Every phase before this one (HAVING, ORDER BY, DISTINCT, EXCLUDE) works on
        // the flat row; path aliases nest only in the finished row. Union rows come
        // from their own stream and are already nested.
        $stream = $this->applyOutputPaths($stream);

        if ($this->unions === []) {
            yield from $stream;
            return;
        }

        $c = $this->collector;
        $seen = [];
        $emit = function (\Traversable $source, bool $deduplicate, ?int $idx) use (&$seen, $c): \Generator {
            foreach ($source as $row) {
                if ($c !== null && $idx !== null) {
                    $c->incrementIn($idx);
                }
                if (!$deduplicate) {
                    if ($c !== null && $idx !== null) {
                        $c->incrementOut($idx);
                    }
                    yield $row;
                    continue;
                }
                $hash = md5(serialize($row));
                if (!isset($seen[$hash])) {
                    $seen[$hash] = true;
                    if ($c !== null && $idx !== null) {
                        $c->incrementOut($idx);
                    }
                    yield $row;
                }
            }
        };

        // Set operations apply left to right: `A UNION ALL B UNION C` is
        // `(A UNION ALL B) UNION C`, so a UNION removes the duplicates of every
        // branch before it, too. Every branch up to the last UNION is deduplicated
        // against one shared set; the UNION ALL branches after it are not.
        $lastUnion = 0;
        foreach ($this->unions as $index => $union) {
            if ($union['type'] === 'UNION') {
                $lastUnion = $index + 1;
            }
        }
        $tracker = $c?->tracker();
        if ($tracker === null) {
            yield from $emit($stream, $lastUnion > 0, null);
        } else {
            // The work of a UNION — reading its branch, the set of rows seen so far —
            // goes to the branch's summary row; the rows of the query's own set go to
            // the first one.
            $cells = array_map(static fn (): PhaseCell => new PhaseCell(), $this->unions);
            $main = $emit($stream, $lastUnion > 0, null);
            yield from $lastUnion > 0 ? $this->measurePhase($main, cell: $cells[0]) : $main;
        }

        $unionCount = count($this->unions);
        foreach ($this->unions as $index => $union) {
            $prefix = $unionCount === 1 ? 'union' : 'union_' . ($index + 1);
            $unionStart = $c !== null ? MonotonicClock::seconds() : null;
            $unionRowsIn = 0;
            $unionRowsOut = 0;
            $deduplicate = $index + 1 <= $lastUnion;

            if ($c === null) {
                foreach ($union['query']->execute() as $row) {
                    if (!$deduplicate) {
                        yield $row;
                        continue;
                    }
                    $hash = md5(serialize($row));
                    if (!isset($seen[$hash])) {
                        $seen[$hash] = true;
                        yield $row;
                    }
                }
                continue;
            }

            $branch = (function () use ($union, $c, $prefix, $deduplicate, &$seen, &$unionRowsIn, &$unionRowsOut) {
                // A branch is run through its own pipeline, so its phases — ORDER BY and
                // JOIN too, which execute() would collect before they could be measured —
                // land in the collector under the branch's prefix.
                $unionResult = $union['query'] instanceof \FQL\Query\Query
                    ? $union['query']->createResult()
                    : $union['query']->execute();
                if ($unionResult instanceof self) {
                    $unionResult->setCollector($c, $prefix);
                }

                foreach ($unionResult as $row) {
                    $unionRowsIn++;
                    if (!$deduplicate) {
                        $unionRowsOut++;
                        yield $row;
                        continue;
                    }
                    $hash = md5(serialize($row));
                    if (!isset($seen[$hash])) {
                        $seen[$hash] = true;
                        $unionRowsOut++;
                        yield $row;
                    }
                }
            })();
            yield from $tracker !== null ? $this->measurePhase($branch, cell: $cells[$index] ?? null) : $branch;

            // Add summary row AFTER sub-phases so it appears last
            $summaryIdx = $c->addPhase($prefix, $union['type'], true);
            if ($unionStart !== null) {
                $c->addTime($summaryIdx, (MonotonicClock::seconds() - $unionStart) * 1000);
            }
            $c->setIncrementIn($summaryIdx, $unionRowsIn);
            $c->setIncrementOut($summaryIdx, $unionRowsOut);
            if (isset($cells[$index])) {
                $c->attachCell($summaryIdx, $cells[$index]);
            }
        }
    }

    /**
     * Charges the time and the memory peak growth while `$inner` works — between
     * pulling a row and handing it on — to the phase (by index, or the given cell).
     * Phases before it enter on top while it pulls, so what they use stays theirs.
     * Without a tracker (EXPLAIN ANALYZE is not running) `$inner` is returned as
     * it is, so a normal query has no extra generator.
     *
     * @template T
     * @param \Traversable<T> $inner
     * @return \Traversable<T>
     */
    private function measurePhase(\Traversable $inner, ?int $index = null, ?PhaseCell $cell = null): \Traversable
    {
        $tracker = $this->collector?->tracker();
        if ($tracker === null || $this->collector === null) {
            return $inner;
        }
        if ($cell === null) {
            if ($index === null) {
                return $inner;
            }
            $cell = $this->collector->cell($index);
        }
        return self::measured($inner, $tracker, $cell);
    }

    /**
     * @template T
     * @param \Traversable<T> $inner
     * @return \Generator<T>
     */
    private static function measured(\Traversable $inner, PhaseTracker $tracker, PhaseCell $cell): \Generator
    {
        $running = true;
        $tracker->enter($cell);
        try {
            foreach ($inner as $row) {
                $tracker->leave($cell);
                $running = false;
                yield $row;
                $tracker->enter($cell);
                $running = true;
            }
        } finally {
            if ($running) {
                $tracker->leave($cell);
            }
        }
    }

    /**
     * @param non-empty-lowercase-string $context
     * @param StreamProviderArrayIteratorValue $item
     */
    private function evaluateConditions(string $context, array $item): bool
    {
        $evaluateGroup = $context === Condition::WHERE ? $this->whereEvaluated : $this->havings;
        return $evaluateGroup->evaluate($item, $context === Condition::WHERE);
    }

    /**
     * @param StreamProviderArrayIteratorValue $item
     * @return array<int|string, mixed>
     * @throws Exception\InvalidArgumentException
     */
    private function applySelect(array $item): array
    {
        $result = [];
        if ($this->selectedFields === []) {
            $result = $this->withoutFromAlias($item);
        }

        foreach ($this->selectedFields as $finalField => $fieldData) {
            // The output-row key is purely a human-readable label, so strip
            // every backtick (not just the outer pair) — a chained path like
            // `` `info`.`orderID`.note `` would otherwise leak inner backticks
            // into the result key. Single/double quotes keep the legacy
            // outer-only behavior because they always wrap the whole alias.
            $fieldName = $this->isQuoted($finalField)
                ? $this->removeQuotes($finalField)
                : $this->removeAllBackticks($finalField);
            if ($fieldName === Query::SELECT_ALL) {
                // array_replace() keeps integer keys, which array_merge() renumbers.
                $result = array_replace($result, $this->withoutFromAlias($item));
                continue;
            } elseif (str_ends_with($fieldData['originField'], '.*')) {
                $expanded = $this->accessNestedValue(
                    $item,
                    $fieldData['originField'],
                    false
                );
                if (is_array($expanded)) {
                    $this->detectAmbiguousFields($result, $expanded, $fieldData['originField']);
                    $result = array_replace($result, $expanded);
                }
                continue;
            } elseif (($fieldData['aggregate'] ?? null) !== null) {
                // Aggregate placeholder — finalized in the grouping phase
                // (see applyAggregations) and re-entered here afterwards.
                $result[$fieldName] = $item[$finalField] ?? null;
                continue;
            } elseif (($fieldData['expression'] ?? null) !== null) {
                // Expression-backed SELECT field — evaluate against the row.
                // Plain column references from the fluent API arrive here wrapped
                // in a synthetic ColumnReferenceNode, so the evaluator handles
                // both trivial lookups and complex AST expressions uniformly.
                $result[$fieldName] = $this->expressionEvaluator()
                    ->evaluate($fieldData['expression'], $item, $result);
                continue;
            }

            // Fallback only reached for legacy paths that don't populate any of
            // function/aggregate/expression (e.g. quoted-literal originField
            // produced outside of Select::addField). Kept for safety.
            $result[$fieldName] = $this->accessNestedValue(
                $item,
                $fieldData['originField'],
                false
            ) ?? $this->accessNestedValue($result, $fieldData['originField'], false)
                ?? (
                    $this->isQuoted($fieldData['originField'])
                        ? Enum\Type::matchByString($this->removeQuotes($fieldData['originField']))
                        : null
                );
        }

        return $result;
    }

    /**
     * The row without the FROM alias: `*` gives the columns of the source once, not
     * also nested under the alias. The alias stays in the row for `p.name` and `p.*`.
     *
     * @param StreamProviderArrayIteratorValue $item
     * @return array<int|string, mixed>
     */
    private function withoutFromAlias(array $item): array
    {
        if ($this->fromAlias !== null) {
            unset($item[$this->fromAlias]);
        }
        return $item;
    }

    /** @var array<string, \FQL\Sql\Support\AliasPath>|null keyed by the flat output key */
    private ?array $outputPaths = null;

    /**
     * SELECT aliases that are output paths (`AS VARIANTS.VARIANT[]`), keyed by the
     * flat key the row carries through the pipeline.
     *
     * @return array<string, \FQL\Sql\Support\AliasPath>
     */
    private function outputPaths(): array
    {
        if ($this->outputPaths !== null) {
            return $this->outputPaths;
        }

        $paths = [];
        foreach ($this->selectedFields as $finalField => $fieldData) {
            if (!$fieldData['alias']) {
                continue;
            }
            $path = \FQL\Sql\Support\AliasPath::parse((string) $finalField);
            if ($path !== null) {
                $paths[$this->outputName((string) $finalField)] = $path;
            }
        }

        return $this->outputPaths = $paths;
    }

    /**
     * @param \Traversable<StreamProviderArrayIteratorValue> $stream
     * @return \Traversable<StreamProviderArrayIteratorValue>
     */
    private function applyOutputPaths(\Traversable $stream): \Traversable
    {
        if ($this->outputPaths() === []) {
            return $stream;
        }

        return (function () use ($stream): \Generator {
            foreach ($stream as $row) {
                yield $this->nestOutputPaths($row);
            }
        })();
    }

    /**
     * Moves each path-alias value from its flat key into the nested place, keeping
     * the column order (the nested value takes the place of its first segment).
     *
     * @param array<int|string, mixed> $row
     * @return array<int|string, mixed>
     * @throws Exception\SelectException when a path runs into another value
     */
    private function nestOutputPaths(array $row): array
    {
        $paths = $this->outputPaths();
        $result = [];
        foreach ($row as $key => $value) {
            $path = $paths[$key] ?? null;
            if ($path === null) {
                if (array_key_exists($key, $result)) {
                    throw $this->outputPathConflict((string) $key);
                }
                $result[$key] = $value;
                continue;
            }

            $target = &$result;
            $last = count($path->segments) - 1;
            foreach ($path->segments as $index => $segment) {
                if ($index === $last) {
                    if (array_key_exists($segment, $target)) {
                        unset($target);
                        throw $this->outputPathConflict((string) $key);
                    }
                    $target[$segment] = $path->list ? \FQL\Sql\Support\AliasPath::toList($value) : $value;
                    break;
                }

                if (!array_key_exists($segment, $target)) {
                    $target[$segment] = [];
                } elseif (!$this->isObjectValue($target[$segment])) {
                    unset($target);
                    throw $this->outputPathConflict((string) $key);
                }
                $target = &$target[$segment];
            }
            unset($target);
        }

        return $result;
    }

    /**
     * A path can only continue into an object (an associative array, or `[]`).
     */
    private function isObjectValue(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    private function outputPathConflict(string $key): Exception\SelectException
    {
        return new Exception\SelectException(sprintf(
            'Alias "%s" overlaps another field in the result row. '
            . 'Use another alias, or backticks for a literal key.',
            $key
        ));
    }

    private ?\FQL\Sql\Runtime\ExpressionEvaluator $expressionEvaluator = null;

    /**
     * Lazily creates a runtime expression evaluator. Shared across the whole
     * stream lifecycle so {@see ExpressionAggregate} and SELECT-expression fields
     * reuse the same function dispatch table.
     */
    private function expressionEvaluator(): \FQL\Sql\Runtime\ExpressionEvaluator
    {
        return $this->expressionEvaluator ??= new \FQL\Sql\Runtime\ExpressionEvaluator();
    }

    /**
     * Detects ambiguous field names when expanding wildcard selects.
     * @param array<int|string, mixed> $existing
     * @param array<int|string, mixed> $expanded
     * @param string $origin
     * @throws Exception\SelectException
     */
    private function detectAmbiguousFields(array $existing, array $expanded, string $origin): void
    {
        $conflicts = array_intersect_key($existing, $expanded);
        if ($conflicts !== []) {
            $conflictKeys = implode(', ', array_keys($conflicts));
            throw new Exception\SelectException(
                sprintf(
                    'Ambiguous field(s) "%s" in "%s" — field(s) already exist in the result set. '
                    . 'Use explicit field selection or aliases to resolve the conflict.',
                    $conflictKeys,
                    $origin
                )
            );
        }
    }

    /**
     * @param array<string|int, mixed> $item
     * @return array<string|int, mixed>
     */
    private function applyExcludeFromSelect(array $item): array
    {
        // Exclude fields
        foreach ($this->excludedFields as $excludedField) {
            $this->removeNestedValue($item, $excludedField);
        }

        // Aggregates computed for an expression, HAVING or ORDER BY (and copied
        // by `*` from the group's row) are not part of the result.
        foreach ($this->hiddenKeys as $key) {
            unset($item[$key]);
        }

        return $item;
    }

    /**
     * @param \Traversable<StreamProviderArrayIteratorValue> $stream
     * @param int|null $whereIdx Pre-allocated collector index for where phase.
     * @param int|null $havingIdx Pre-allocated collector index for having phase.
     * @param int|null $limitIdx Pre-allocated collector index for limit phase (stream limit).
     * @return \Traversable<StreamProviderArrayIteratorValue>
     * @throws Exception\InvalidArgumentException
     */
    private function applyBaseStream(
        \Traversable $stream,
        ?int $whereIdx = null,
        ?int $havingIdx = null,
        ?int $limitIdx = null
    ): \Traversable {
        $count = 0;
        $currentOffset = 0;
        $applyLimitAtStream = $this->isLimitable() && !$this->isSortable();
        $sortable = $this->isSortable();
        $c = $this->collector;

        foreach ($stream as $item) {
            if ($c !== null && $whereIdx !== null) {
                $c->incrementIn($whereIdx);
                $c->startAccumulator($whereIdx);
            }
            if (!$this->evaluateConditions(Condition::WHERE, $item)) {
                if ($c !== null && $whereIdx !== null) {
                    $c->stopAccumulator($whereIdx);
                }
                continue;
            }
            if ($c !== null && $whereIdx !== null) {
                $c->incrementOut($whereIdx);
                $c->stopAccumulator($whereIdx);
            }

            $resultItem = $this->applySelect($item);

            if ($c !== null && $havingIdx !== null) {
                $c->incrementIn($havingIdx);
                $c->startAccumulator($havingIdx);
            }
            if (!$this->evaluateConditions(Condition::HAVING, $resultItem)) {
                if ($c !== null && $havingIdx !== null) {
                    $c->stopAccumulator($havingIdx);
                }
                continue;
            }
            if ($c !== null && $havingIdx !== null) {
                $c->incrementOut($havingIdx);
                $c->stopAccumulator($havingIdx);
            }

            if ($this->distinct) {
                $hash = md5(serialize($resultItem));
                if (isset($seen[$hash])) {
                    continue;
                }
                $seen[$hash] = true;
            }

            if ($c !== null && $limitIdx !== null) {
                $c->incrementIn($limitIdx);
                $c->startAccumulator($limitIdx);
            }
            if ($applyLimitAtStream && $this->offset !== null && $currentOffset < $this->offset) {
                $currentOffset++;
                if ($c !== null && $limitIdx !== null) {
                    $c->stopAccumulator($limitIdx);
                }
                continue;
            }
            if ($c !== null && $limitIdx !== null) {
                $c->stopAccumulator($limitIdx);
            }

            if ($sortable) {
                // Sort keys are taken here, where both the output row (before
                // EXCLUDE) and the source row are at hand; they travel to the
                // sort as the generator key.
                yield $this->computeSortKeys($resultItem, $item) => $this->applyExcludeFromSelect($resultItem);
            } else {
                yield $this->applyExcludeFromSelect($resultItem);
            }

            if ($c !== null && $limitIdx !== null) {
                $c->incrementOut($limitIdx);
            }

            $count++;
            if ($applyLimitAtStream && $this->limit !== null && $count >= $this->limit) {
                break;
            }
        }
    }

    /**
     * @param \Traversable<StreamProviderArrayIteratorValue> $stream
     * @param int|null $whereIdx Pre-allocated collector index for where phase.
     * @param int|null $groupIdx Pre-allocated collector index for group phase.
     * @param int|null $havingIdx Pre-allocated collector index for having phase.
     * @param int|null $limitIdx Pre-allocated collector index for limit phase (stream limit).
     * @return \Generator<StreamProviderArrayIteratorValue>
     * @throws Exception\InvalidArgumentException
     */
    private function applyGrouping(
        \Traversable $stream,
        ?int $whereIdx = null,
        ?int $groupIdx = null,
        ?int $havingIdx = null,
        ?int $limitIdx = null
    ): \Traversable {
        $groupedData = [];
        $groupKey = Query::SELECT_ALL;
        $aggregateSpecs = $this->getAggregateSpecs();
        $applyLimitAtStream = $this->isLimitable() && !$this->isSortable();
        $c = $this->collector;

        foreach ($stream as $item) {
            if ($c !== null && $whereIdx !== null) {
                $c->incrementIn($whereIdx);
                $c->startAccumulator($whereIdx);
            }
            if (!$this->evaluateConditions(Condition::WHERE, $item)) {
                if ($c !== null && $whereIdx !== null) {
                    $c->stopAccumulator($whereIdx);
                }
                continue;
            }
            if ($c !== null && $whereIdx !== null) {
                $c->incrementOut($whereIdx);
                $c->stopAccumulator($whereIdx);
            }

            if ($c !== null && $groupIdx !== null) {
                $c->incrementIn($groupIdx);
                $c->startAccumulator($groupIdx);
            }

            if ($this->hasPhase('group')) {
                $groupKey = $this->createGroupKey($item);
            }

            if (!isset($groupedData[$groupKey])) {
                $groupedData[$groupKey] = $this->createGroupState(
                    $item,
                    $aggregateSpecs
                );
                if ($c !== null && $groupIdx !== null) {
                    $c->stopAccumulator($groupIdx);
                }
                continue;
            }

            $evaluator = $this->expressionEvaluator();
            foreach ($aggregateSpecs as $finalField => $spec) {
                $value = $evaluator->evaluate($spec['expression'], $item);
                /** @var class-string<\FQL\Functions\Core\AggregateFunction> $class */
                $class = $spec['class'];
                $groupedData[$groupKey]['accumulators'][$finalField] = $class::accumulate(
                    $groupedData[$groupKey]['accumulators'][$finalField],
                    $value
                );
            }
            if ($c !== null && $groupIdx !== null) {
                $c->stopAccumulator($groupIdx);
            }
        }

        if ($c !== null && $groupIdx !== null) {
            $c->incrementOut($groupIdx);
            for ($i = 1; $i < count($groupedData); $i++) {
                $c->incrementOut($groupIdx);
            }
        }

        if ($groupKey === Query::SELECT_ALL) {
            if (empty($groupedData[Query::SELECT_ALL] ?? null)) {
                return yield from [];
            }

            $aggregatedItem = $this->applyAggregations($groupedData[Query::SELECT_ALL], $aggregateSpecs);

            if ($c !== null && $havingIdx !== null) {
                $c->incrementIn($havingIdx);
                $c->startAccumulator($havingIdx);
            }
            if (!$this->evaluateConditions(Condition::HAVING, $aggregatedItem)) {
                if ($c !== null && $havingIdx !== null) {
                    $c->stopAccumulator($havingIdx);
                }
                return yield from [];
            }
            if ($c !== null && $havingIdx !== null) {
                $c->incrementOut($havingIdx);
                $c->stopAccumulator($havingIdx);
            }

            if ($c !== null && $limitIdx !== null) {
                $c->incrementIn($limitIdx);
                $c->incrementOut($limitIdx);
            }

            return $this->isSortable()
                ? yield $this->computeSortKeys($aggregatedItem) => $this->applyExcludeFromSelect($aggregatedItem)
                : yield $this->applyExcludeFromSelect($aggregatedItem);
        }

        $count = 0;
        $currentOffset = 0;
        foreach ($groupedData as $groupState) {
            $aggregatedItem = $this->applyAggregations($groupState, $aggregateSpecs);

            if ($c !== null && $havingIdx !== null) {
                $c->incrementIn($havingIdx);
                $c->startAccumulator($havingIdx);
            }
            if (!$this->evaluateConditions(Condition::HAVING, $aggregatedItem)) {
                if ($c !== null && $havingIdx !== null) {
                    $c->stopAccumulator($havingIdx);
                }
                continue;
            }
            if ($c !== null && $havingIdx !== null) {
                $c->incrementOut($havingIdx);
                $c->stopAccumulator($havingIdx);
            }

            if ($c !== null && $limitIdx !== null) {
                $c->incrementIn($limitIdx);
                $c->startAccumulator($limitIdx);
            }
            if ($applyLimitAtStream && $this->offset !== null && $currentOffset < $this->offset) {
                $currentOffset++;
                if ($c !== null && $limitIdx !== null) {
                    $c->stopAccumulator($limitIdx);
                }
                continue;
            }
            if ($c !== null && $limitIdx !== null) {
                $c->stopAccumulator($limitIdx);
            }

            if ($this->isSortable()) {
                // GROUP BY sorts by output columns and aggregates only (no source row).
                yield $this->computeSortKeys($aggregatedItem) => $this->applyExcludeFromSelect($aggregatedItem);
            } else {
                yield $this->applyExcludeFromSelect($aggregatedItem);
            }

            if ($c !== null && $limitIdx !== null) {
                $c->incrementOut($limitIdx);
            }

            $count++;
            if ($applyLimitAtStream && $this->limit !== null && $count >= $this->limit) {
                break;
            }
        }
    }

    /**
     * Finalises all aggregates for a group, folds the results into the group's
     * first row, and pipes it through `applySelect()` so downstream SELECT
     * expressions can reference the computed aggregate values.
     *
     * @param array{firstItem: array<int|string, mixed>, accumulators: array<string, mixed>} $groupState
     * @param array<string, AggregateSpec> $aggregateSpecs
     * @return array<int|string, mixed>
     */
    private function applyAggregations(array $groupState, array $aggregateSpecs): array
    {
        $aggregatedItem = $groupState['firstItem'];
        foreach ($aggregateSpecs as $finalField => $spec) {
            /** @var class-string<\FQL\Functions\Core\AggregateFunction> $class */
            $class = $spec['class'];
            $accumulator = $groupState['accumulators'][$finalField] ?? $class::initial($spec['options']);
            $aggregatedItem[$finalField] = $class::finalize($accumulator);
        }
        // A hidden aggregate the SELECT already computes takes the SELECT field's
        // value, before applySelect() so that SELECT expressions can read it too
        // (`ROUND(AVG(price), 2)` next to `AVG(price) AS a`).
        foreach ($this->hiddenAggregateAliases as $key => $field) {
            $aggregatedItem[$key] = $aggregatedItem[$field];
        }

        $result = $this->applySelect($aggregatedItem);
        // HAVING and ORDER BY read the hidden aggregates from the output row;
        // applyExcludeFromSelect() removes them.
        foreach ($this->hiddenKeys as $key) {
            $result[$key] = $aggregatedItem[$key];
        }
        return $result;
    }

    /**
     * Snapshot of aggregate metadata captured on the query's SELECT fields.
     * Keyed by the final field name / alias.
     *
     * @return array<string, AggregateSpec>
     */
    private function getAggregateSpecs(): array
    {
        $specs = [];
        foreach ($this->selectedFields as $finalField => $fieldData) {
            $aggregate = $fieldData['aggregate'] ?? null;
            if ($aggregate !== null) {
                $specs[$finalField] = $aggregate;
            }
        }
        return $specs + $this->hiddenAggregates;
    }

    /**
     * The hidden aggregates, and the ones among them the SELECT already computes.
     *
     * @return array{array<string, AggregateSpec>, array<string, string>}
     */
    private function collectHiddenAggregates(): array
    {
        $expressions = [];
        foreach ($this->selectedFields as $fieldData) {
            if ($fieldData['aggregate'] === null && $fieldData['expression'] !== null) {
                $expressions[] = $fieldData['expression'];
            }
        }
        array_push($expressions, ...self::conditionExpressions($this->havings));
        foreach ($this->orderings as $entry) {
            $expressions[] = $entry['expression'];
        }

        $hidden = [];
        foreach ($expressions as $expression) {
            foreach (\FQL\Sql\Runtime\AggregateCall::findIn($expression) as $call) {
                // COLLECT_OBJECT needs its SELECT-level options; it stays a SELECT field.
                if (strtoupper($call->name) === 'COLLECT_OBJECT') {
                    continue;
                }
                $hidden[\FQL\Sql\Runtime\AggregateCall::key($call)] ??= \FQL\Sql\Runtime\AggregateCall::spec($call);
            }
        }
        if ($hidden === []) {
            return [[], []];
        }

        // SELECT aggregates by what they compute; the first field wins.
        $selected = [];
        foreach ($this->selectedFields as $finalField => $fieldData) {
            $aggregate = $fieldData['aggregate'] ?? null;
            $signature = $aggregate !== null ? \FQL\Sql\Runtime\AggregateCall::signature($aggregate) : null;
            if ($signature !== null) {
                $selected[$signature] ??= (string) $finalField;
            }
        }

        $aliases = [];
        foreach ($hidden as $key => $spec) {
            $field = $selected[\FQL\Sql\Runtime\AggregateCall::signature($spec)] ?? null;
            if ($field !== null) {
                $aliases[$key] = $field;
                unset($hidden[$key]);
            }
        }
        return [$hidden, $aliases];
    }

    /**
     * The expressions of a condition group built from FQL (ExpressionCondition),
     * nested groups included.
     *
     * @return list<\FQL\Sql\Ast\Expression\ExpressionNode>
     */
    private static function conditionExpressions(\FQL\Conditions\GroupCondition $group): array
    {
        $expressions = [];
        foreach ($group->getConditions() as $envelope) {
            $condition = $envelope->condition;
            if ($condition instanceof \FQL\Conditions\GroupCondition) {
                array_push($expressions, ...self::conditionExpressions($condition));
            } elseif ($condition instanceof \FQL\Conditions\ExpressionCondition) {
                $expressions[] = $condition->left;
                foreach (is_array($condition->right) ? $condition->right : [$condition->right] as $right) {
                    if ($right instanceof \FQL\Sql\Ast\Expression\ExpressionNode) {
                        $expressions[] = $right;
                    }
                }
            }
        }
        return $expressions;
    }

    /**
     * @param StreamProviderArrayIteratorValue $item
     * @param array<string, AggregateSpec> $aggregateSpecs
     * @return array{firstItem: array<int|string, mixed>, accumulators: array<string, mixed>}
     */
    private function createGroupState(
        array $item,
        array $aggregateSpecs
    ): array {
        $state = [
            'firstItem' => $item,
            'accumulators' => [],
        ];

        $evaluator = $this->expressionEvaluator();
        foreach ($aggregateSpecs as $finalField => $spec) {
            /** @var class-string<\FQL\Functions\Core\AggregateFunction> $class */
            $class = $spec['class'];
            $value = $evaluator->evaluate($spec['expression'], $item);
            $state['accumulators'][$finalField] = $class::accumulate(
                $class::initial($spec['options']),
                $value
            );
        }

        return $state;
    }

    /**
     * @param \Traversable<StreamProviderArrayIteratorValue> $iterator
     * @param int|null $sortIdx Pre-allocated collector index for sort phase.
     * @param int $skip Number of leading rows the consumer drops (OFFSET, dropped by
     *        {@see applyLimit()}). They are yielded as empty arrays and never restored,
     *        so OFFSET is still applied in one place and EXPLAIN ANALYZE counts the
     *        same rows.
     * @return \Traversable<StreamProviderArrayIteratorValue>
     * @throws Exception\SortException
     */
    private function applySorting(\Traversable $iterator, ?int $sortIdx = null, int $skip = 0): \Traversable
    {
        if ($this->orderings === []) {
            return $iterator;
        }

        $c = $this->collector;

        if ($c !== null && $sortIdx !== null) {
            $c->startTimer($sortIdx);
        }

        // When an upper bound is known (ORDER BY ... LIMIT) we only ever emit
        // the first `offset + limit` rows, so there is no need to materialise
        // the whole stream just to throw most of it away. A bounded heap keeps
        // memory at O(offset + limit) instead of O(N). OFFSET-only queries have
        // no upper bound and fall back to the full in-memory sort.
        $sorted = $this->limit !== null
            ? $this->applyBoundedSort($iterator, $this->limit + ($this->offset ?? 0), $sortIdx, $skip)
            : $this->applyFullSort($iterator, $sortIdx, $skip);
        yield from $this->measurePhase($sorted, $sortIdx);

        if ($c !== null && $sortIdx !== null) {
            $c->stopTimer($sortIdx);
        }
    }

    /**
     * Unbounded sort: buffers the whole stream and sorts it with a stable
     * {@see usort()}. Used when no upper bound is known (plain ORDER BY, or
     * ORDER BY with OFFSET only).
     *
     * Decorate-sort-undecorate (a.k.a. Schwartzian transform): the ORDER BY keys
     * arrive with every row as the generator key, computed once per row in the
     * projection ({@see computeSortKeys()}), and the comparator only compares
     * those pre-computed values held in memory — O(N) key evaluations rather
     * than O(N log N). usort is stable on PHP 8+, so a full tie keeps insertion
     * order. Keys of a multi-column ORDER BY are kept per column, not as one
     * small array per row.
     *
     * The rows wait for the sort serialized in one temporary stream (in memory
     * up to {@see self::SORT_BUFFER_MEMORY}, on disk past it) and are read back
     * one at a time in sorted order, so the sort itself holds the keys, the byte
     * offsets and the permutation — not the rows. The first $skip rows in sorted
     * order are yielded as empty arrays without being read back.
     *
     * @param \Traversable<array<int, mixed>, StreamProviderArrayIteratorValue> $iterator rows keyed by
     *        their sort keys
     * @param int $skip see {@see applySorting()}
     * @return \Generator<StreamProviderArrayIteratorValue>
     * @throws Exception\SortException
     */
    private function applyFullSort(\Traversable $iterator, ?int $sortIdx = null, int $skip = 0): \Generator
    {
        $c = $this->collector;
        $directions = $this->sortDirections();
        $singleKey = count($directions) === 1;

        $buffer = fopen('php://temp/maxmemory:' . self::SORT_BUFFER_MEMORY, 'w+b');
        if ($buffer === false) {
            throw new Exception\SortException('unable to open a temporary stream for the rows');
        }

        try {
            $keys = $singleKey ? [] : array_fill(0, count($directions), []);
            // Byte offset of every row in the buffer, plus the end of the last
            // one: row $i spans $offsets[$i] .. $offsets[$i + 1].
            $offsets = [];
            $position = 0;
            $pending = '';
            foreach ($iterator as $rowKeys => $item) {
                if ($c !== null && $sortIdx !== null) {
                    $c->incrementIn($sortIdx);
                }

                $payload = serialize($item);
                $offsets[] = $position;
                $position += strlen($payload);
                // Writes are batched: once the buffer lives on disk, a write per
                // row would cost a system call per row.
                $pending .= $payload;
                if (strlen($pending) >= self::SORT_WRITE_CHUNK) {
                    self::writeSortBuffer($buffer, $pending);
                    $pending = '';
                }

                if ($singleKey) {
                    $keys[] = $rowKeys[0];
                } else {
                    foreach ($rowKeys as $i => $key) {
                        $keys[$i][] = $key;
                    }
                }
            }
            self::writeSortBuffer($buffer, $pending);
            unset($pending, $payload, $item);
            $offsets[] = $position;

            $indices = self::sortIndices($keys, $directions, count($offsets) - 1);
            unset($keys);

            foreach ($indices as $position => $i) {
                if ($position < $skip) {
                    if ($c !== null && $sortIdx !== null) {
                        $c->incrementOut($sortIdx);
                    }
                    yield [];
                    continue;
                }

                $offset = $offsets[$i];
                $length = $offsets[$i + 1] - $offset;
                $payload = stream_get_contents($buffer, $length, $offset);
                if ($payload === false || strlen($payload) !== $length) {
                    throw new Exception\SortException('unable to read a buffered row back');
                }

                $row = unserialize($payload, ['allowed_classes' => false]);
                if (!is_array($row)) {
                    throw new Exception\SortException('unable to restore a buffered row');
                }

                if ($c !== null && $sortIdx !== null) {
                    $c->incrementOut($sortIdx);
                }
                yield $row;
            }
        } finally {
            // Also runs when the consumer stops early and the generator is destroyed.
            fclose($buffer);
        }
    }

    /**
     * @param resource $buffer
     * @throws Exception\SortException
     */
    private static function writeSortBuffer($buffer, string $data): void
    {
        if ($data !== '' && fwrite($buffer, $data) !== strlen($data)) {
            throw new Exception\SortException('unable to write rows to the temporary stream');
        }
    }

    /**
     * Returns the row indices 0..$count-1 in stable ORDER BY order.
     *
     * @param array<int, mixed> $keys one key per row, or (several keys) one list of keys per ORDER BY column
     * @param array<int, Enum\Sort> $directions
     * @return array<int, int>
     */
    private static function sortIndices(array $keys, array $directions, int $count): array
    {
        $indices = $count > 0 ? range(0, $count - 1) : [];
        if (count($directions) === 1) {
            $direction = $directions[0];
            usort($indices, static fn (int $a, int $b): int => $direction === Enum\Sort::ASC
                ? ($keys[$a] <=> $keys[$b])
                : ($keys[$b] <=> $keys[$a]));

            return $indices;
        }

        usort($indices, static function (int $a, int $b) use ($keys, $directions): int {
            foreach ($directions as $i => $direction) {
                $column = $keys[$i];
                $cmp = $direction === Enum\Sort::ASC
                    ? ($column[$a] <=> $column[$b])
                    : ($column[$b] <=> $column[$a]);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return 0;
        });

        return $indices;
    }

    /**
     * Top-N sort for bounded queries (ORDER BY ... LIMIT).
     *
     * Feeds the stream into a {@see BoundedSortHeap}, which retains at most
     * `$capacity` rows, capping memory at O($capacity) instead of O(N). The
     * sort keys arrive with every row as the generator key ({@see computeSortKeys()}).
     * The first $skip rows in sorted order are yielded as empty arrays: they are
     * never extracted from the heap or unserialized.
     *
     * @param \Traversable<array<int, mixed>, StreamProviderArrayIteratorValue> $iterator rows keyed by
     *        their sort keys
     * @param int $skip see {@see applySorting()}
     * @return \Generator<StreamProviderArrayIteratorValue>
     */
    private function applyBoundedSort(
        \Traversable $iterator,
        int $capacity,
        ?int $sortIdx = null,
        int $skip = 0
    ): \Generator {
        $c = $this->collector;

        $heap = new BoundedSortHeap($this->sortDirections(), $capacity);
        foreach ($iterator as $rowKeys => $item) {
            if ($c !== null && $sortIdx !== null) {
                $c->incrementIn($sortIdx);
            }

            $heap->offer($rowKeys, $item);
        }
        unset($item);

        $skipped = max(0, min($skip, count($heap)));
        $rows = $heap->drain($skip);
        unset($heap);

        for ($n = 0; $n < $skipped; $n++) {
            if ($c !== null && $sortIdx !== null) {
                $c->incrementOut($sortIdx);
            }
            yield [];
        }

        foreach ($rows as $item) {
            if ($c !== null && $sortIdx !== null) {
                $c->incrementOut($sortIdx);
            }
            yield $item;
        }
    }

    /**
     * @return array<int, Enum\Sort>
     */
    private function sortDirections(): array
    {
        return array_map(static fn (array $entry): Enum\Sort => $entry['sort'], $this->orderings);
    }

    /**
     * Evaluates the ORDER BY keys of one row, once, in the projection — before
     * EXCLUDE, so a sort by an excluded or not selected column needs no extra
     * pass over the data. A column of the output row (a SELECT alias or field)
     * takes precedence; anything else is read from the source row. With GROUP BY
     * there is no source row: only output columns and aggregates sort.
     *
     * @param array<int|string, mixed> $resultItem output row before EXCLUDE
     * @param array<int|string, mixed> $sourceItem source (joined) row
     * @return array<int, mixed>
     */
    private function computeSortKeys(array $resultItem, array $sourceItem = []): array
    {
        $evaluator = $this->expressionEvaluator();
        $keys = [];
        foreach ($this->orderings as $entry) {
            $expression = $entry['expression'];
            if (
                $expression instanceof \FQL\Sql\Ast\Expression\ColumnReferenceNode
                && array_key_exists($expression->name, $resultItem)
            ) {
                // Exact precedence for a plain output column, even when it is NULL.
                $keys[] = $resultItem[$expression->name];
                continue;
            }
            $keys[] = $evaluator->evaluate($expression, $resultItem, $sourceItem);
        }

        return $keys;
    }

    /**
     * SELECT DISTINCT de-duplicates the output rows, so (as in SQL) it can only
     * be sorted by what the output holds: a selected field or alias that is not
     * excluded, an expression written exactly as a selected one, or with `*` a
     * source column that is not excluded. GROUP BY queries keep their rules.
     *
     * @throws Exception\QueryLogicException
     */
    private function validateDistinctOrderings(): void
    {
        if (!$this->distinct || $this->orderings === [] || $this->isGroupable()) {
            return;
        }

        $excluded = [];
        foreach ($this->excludedFields as $field) {
            $excluded[$this->outputName($field)] = true;
        }

        $output = [];
        $hasStar = false;
        foreach ($this->selectedFields as $field => $data) {
            if ($field === Query::SELECT_ALL || str_ends_with($data['originField'], '.*')) {
                $hasStar = true;
                continue;
            }
            $name = $this->outputName($field);
            if (!isset($excluded[$name])) {
                $output[$name] = true;
            }
        }

        $compiler = new \FQL\Sql\Builder\ExpressionCompiler();
        foreach ($this->orderings as $entry) {
            $expression = $entry['expression'];
            if (isset($output[$compiler->renderExpression($expression)])) {
                continue;
            }

            $columns = \FQL\Sql\Lint\AstWalker::findAll(
                $expression,
                \FQL\Sql\Ast\Expression\ColumnReferenceNode::class
            );
            foreach ($columns as $column) {
                $name = $this->outputName($column->name);
                if (isset($output[$name]) || ($hasStar && !isset($excluded[$name]))) {
                    continue;
                }

                throw new Exception\QueryLogicException(sprintf(
                    'ORDER BY "%s" is not in the SELECT DISTINCT output; select it or remove DISTINCT',
                    $name
                ));
            }
        }
    }

    private function outputName(string $field): string
    {
        return $this->isQuoted($field) ? $this->removeQuotes($field) : $this->removeAllBackticks($field);
    }

    /**
     * @param \Traversable<StreamProviderArrayIteratorValue> $data
     * @param int|null $limitIdx Pre-allocated collector index for limit phase.
     * @return \Generator<StreamProviderArrayIteratorValue>
     */
    private function applyLimit(\Traversable $data, ?int $limitIdx = null): \Generator
    {
        $count = 0;
        $currentOffset = 0;
        $c = $this->collector;

        if ($c !== null && $limitIdx !== null) {
            $c->startTimer($limitIdx);
        }

        foreach ($this->measurePhase($data, $limitIdx) as $item) {
            if ($c !== null && $limitIdx !== null) {
                $c->incrementIn($limitIdx);
            }

            if ($this->offset !== null && $currentOffset < $this->offset) {
                $currentOffset++;
                continue;
            }

            yield $item;

            if ($c !== null && $limitIdx !== null) {
                $c->incrementOut($limitIdx);
            }

            $count++;
            if ($this->limit !== null && $count >= $this->limit) {
                break;
            }
        }

        if ($c !== null && $limitIdx !== null) {
            $c->stopTimer($limitIdx);
        }
    }

    /**
     * Creates a group key based on GROUP BY fields.
     * @param StreamProviderArrayIteratorValue $item
     * @return string
     */
    private function createGroupKey(array $item): string
    {
        $evaluator = $this->expressionEvaluator();
        $keyParts = [];
        foreach ($this->groupByExpressions as $field) {
            $value = $evaluator->evaluate($field, $item);
            $keyParts[] = $value ?? '';
        }

        return implode('|', $keyParts);
    }

    /**
     * The GROUP BY fields as they are evaluated on each input row: a bare name that
     * is a SELECT alias stands for the alias's expression (`SELECT LOWER(name) AS n …
     * GROUP BY n` groups by `LOWER(name)`), as ORDER BY and HAVING already read aliases.
     * An alias wins over a source column of the same name. Grouping by the alias of an
     * aggregate is an error.
     *
     * @return array<int, \FQL\Sql\Ast\Expression\ExpressionNode>
     * @throws Exception\QueryLogicException
     */
    private function resolveGroupByAliases(): array
    {
        $resolved = [];
        foreach ($this->groupByFields as $field) {
            $name = $field instanceof \FQL\Sql\Ast\Expression\ColumnReferenceNode ? $field->name : null;
            $selected = $name !== null ? ($this->selectedFields[$name] ?? null) : null;
            if ($selected === null || !$selected['alias']) {
                $resolved[] = $field;
                continue;
            }
            if ($selected['aggregate'] !== null) {
                throw new Exception\QueryLogicException(sprintf(
                    'GROUP BY cannot use "%s": it is the alias of an aggregate function',
                    $name
                ));
            }
            $resolved[] = $selected['expression'] ?? $field;
        }
        return $resolved;
    }

    /**
     * WHERE as it is evaluated on each input row. WHERE runs before SELECT, so it cannot
     * read a SELECT alias, as in SQL: a name in WHERE that is a SELECT alias reads the
     * field of the row with that name, as any column, and throws
     * {@see Exception\QueryLogicException} when it is read for a row without such a
     * field. It read null there, so `SELECT LOWER(brand) AS b … WHERE b = "lelit"`
     * silently returned no rows. The check is made when the name is read, so a CASE
     * branch that is not taken does not throw. A source column with the same name keeps
     * being read; a source without a fixed set of columns (JSON, XML, …) decides row by
     * row, and a field with the value null counts.
     *
     * Names are matched by the key of the row they read, with the rules of the field
     * access and of {@see \FQL\Sql\Support\AliasPath}: `b` and `` `b` `` read the key
     * `b`, `` `b.label` `` the key `b.label`. `AS info.price` is an output path, not a
     * key, so `WHERE info.price` stays the path of the source. The query keeps WHERE as
     * written.
     */
    private function guardWhereAliases(): \FQL\Conditions\GroupCondition
    {
        if (count($this->where) === 0) {
            return $this->where;
        }
        $aliases = $this->whereAliases();
        if ($aliases === [] || !$this->namesAlias($this->where, $aliases)) {
            return $this->where;
        }

        $guarded = new \FQL\Conditions\WhereConditionGroup();
        $this->addGuardedConditions($this->where, $guarded, $aliases);
        return $guarded;
    }

    /**
     * The SELECT aliases WHERE cannot read, by the key of the result row they name, with
     * the error for reading one: aliases that are one key (not an output path such as
     * `info.price` or `tags[]`, not `*`).
     *
     * @return array<string, string> key => message
     */
    private function whereAliases(): array
    {
        $aliases = [];
        foreach ($this->selectedFields as $finalField => $fieldData) {
            $finalField = (string) $finalField;
            if (!$fieldData['alias'] || str_ends_with($fieldData['originField'], '.*')) {
                continue;
            }
            try {
                if (\FQL\Sql\Support\AliasPath::parse($finalField) !== null) {
                    continue;
                }
                $key = \FQL\Sql\Support\AliasPath::segmentsOf($finalField, true)[0];
            } catch (Exception\AliasException) {
                continue;
            }
            if ($key !== '' && $key !== '*') {
                $aliases[$key] = $this->whereAliasError($key, $fieldData);
            }
        }
        return $aliases;
    }

    /**
     * The key of the row a field reference reads when it is one key, as
     * {@see accessNestedValue()} reads it (`b`, `` `b` `` → `b`, `` `b.label` `` →
     * `b.label`); null for a path (`info.price`), `*`, `[]` or a name in quotes.
     */
    private function plainFieldKey(string $field): ?string
    {
        if ($field === '' || $this->isQuoted($field)) {
            return null;
        }
        try {
            $compiled = $this->compilePath($field);
        } catch (Exception\InvalidArgumentException) {
            return null;
        }
        if (is_string($compiled)) {
            return $compiled;
        }
        if (count($compiled) === 1 && !$compiled[0]['iterate'] && !$compiled[0]['wildcard']) {
            return $compiled[0]['key'];
        }
        return null;
    }

    /**
     * The error for a row without a field named as the alias, with what to write
     * instead: the alias's expression, or HAVING for the alias of an aggregate.
     *
     * @param SelectedField $fieldData
     */
    private function whereAliasError(string $name, array $fieldData): string
    {
        $expression = $fieldData['expression'];
        if (
            $fieldData['aggregate'] !== null
            || ($expression !== null && \FQL\Sql\Runtime\AggregateCall::findIn($expression) !== [])
        ) {
            return sprintf(
                'WHERE cannot use "%s": it is the alias of an aggregate function, which is computed '
                    . 'after WHERE; filter by it in HAVING',
                $name
            );
        }
        return sprintf(
            'WHERE cannot use "%s": it is a SELECT alias, and WHERE runs before SELECT; '
                . 'repeat its expression in WHERE, or filter by the alias in HAVING',
            $name
        );
    }

    /**
     * @param array<string, string> $aliases
     */
    private function namesAlias(\FQL\Conditions\GroupCondition $group, array $aliases): bool
    {
        foreach ($group->getConditions() as $envelope) {
            $condition = $envelope->condition;
            $names = $condition instanceof \FQL\Conditions\GroupCondition
                ? $this->namesAlias($condition, $aliases)
                : $this->aliasReads($condition, $aliases) !== [];
            if ($names) {
                return true;
            }
        }
        return false;
    }

    /**
     * Copies the conditions of `$from` into `$to`, each condition that names an alias
     * made to throw when it reads the alias for a row without that field: a fluent
     * field in a {@see \FQL\Conditions\SelectAliasCondition}, an expression with
     * {@see \FQL\Conditions\ExpressionCondition::withMissingFieldErrors()}.
     *
     * @param array<string, string> $aliases
     */
    private function addGuardedConditions(
        \FQL\Conditions\GroupCondition $from,
        \FQL\Conditions\GroupCondition $to,
        array $aliases
    ): void {
        foreach ($from->getConditions() as $envelope) {
            $condition = $envelope->condition;
            if ($condition instanceof \FQL\Conditions\GroupCondition) {
                $group = new \FQL\Conditions\GroupCondition($condition->logicalOperator, $to);
                $this->addGuardedConditions($condition, $group, $aliases);
                $condition = $group;
            } elseif (($reads = $this->aliasReads($condition, $aliases)) !== []) {
                if ($condition instanceof \FQL\Conditions\SimpleCondition) {
                    [$key, $message] = reset($reads);
                    $condition = new \FQL\Conditions\SelectAliasCondition($condition, $key, $message);
                } elseif ($condition instanceof \FQL\Conditions\ExpressionCondition) {
                    $condition = $condition->withMissingFieldErrors($reads);
                }
            }
            $to->addCondition($envelope->logicalOperator, $condition);
        }
    }

    /**
     * The names a single condition reads that are SELECT aliases, as written => [the
     * key of the row, the message]. The value of a fluent condition
     * (`where('brand', Operator::EQUAL, 'b')`) is not read as an alias: a name the row
     * does not have is the literal there.
     *
     * @param array<string, string> $aliases
     * @return array<string, array{string, string}>
     */
    private function aliasReads(Condition $condition, array $aliases): array
    {
        if ($condition instanceof \FQL\Conditions\SimpleCondition) {
            $columns = [$condition->field];
        } elseif ($condition instanceof \FQL\Conditions\ExpressionCondition) {
            $columns = $this->columnNames([$condition->left, $condition->right]);
        } else {
            return [];
        }
        $reads = [];
        foreach ($columns as $column) {
            $key = $this->plainFieldKey($column);
            if ($key !== null && isset($aliases[$key])) {
                $reads[$column] = [$key, $aliases[$key]];
            }
        }
        return $reads;
    }

    /**
     * The column names an expression reads, a subquery's own excluded. A name in
     * quotes is a literal, not a column.
     *
     * @return list<string>
     */
    private function columnNames(mixed $value): array
    {
        $names = [];
        $this->collectColumnNames($value, $names);
        return $names;
    }

    /**
     * @param list<string> $names
     */
    private function collectColumnNames(mixed $value, array &$names): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collectColumnNames($item, $names);
            }
            return;
        }
        // Only AST nodes (CASE branches and condition groups included), not enums or values.
        if (!is_object($value) || !str_starts_with($value::class, 'FQL\\Sql\\Ast\\')) {
            return;
        }
        if ($value instanceof \FQL\Sql\Ast\Expression\ColumnReferenceNode) {
            if (!$this->isQuoted($value->name)) {
                $names[] = $value->name;
            }
            return;
        }
        if ($value instanceof \FQL\Sql\Ast\Expression\SubQueryNode) {
            return;
        }
        foreach (get_object_vars($value) as $child) {
            $this->collectColumnNames($child, $names);
        }
    }

    private function hasPhase(string $phase): bool
    {
        $phaseArray = [];
        if ($this->joins !== []) {
            $phaseArray[] = 'join';
        }

        if ($this->groupByFields !== []) {
            $phaseArray[] = 'group';
        }

        if ($this->orderings !== []) {
            $phaseArray[] = 'sort';
        }

        if ($this->limit !== null || $this->offset !== null) {
            $phaseArray[] = 'limit';
        }

        return in_array($phase, $phaseArray, true);
    }

    public function hasJoin(): bool
    {
        return $this->hasPhase('join');
    }

    public function isSortable(): bool
    {
        return $this->hasPhase('sort');
    }

    public function isGroupable(): bool
    {
        if ($this->hiddenAggregates !== []) {
            return true;
        }
        foreach ($this->selectedFields as $data) {
            // Any aggregate registered on a SELECT field forces the grouping phase
            // so it gets a chance to accumulate and finalize over the full stream.
            if (($data['aggregate'] ?? null) !== null) {
                return true;
            }
        }

        return $this->hasPhase('group');
    }

    public function isLimitable(): bool
    {
        return $this->hasPhase('limit');
    }
}
