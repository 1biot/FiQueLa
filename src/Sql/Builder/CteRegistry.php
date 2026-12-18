<?php

namespace FQL\Sql\Builder;

use FQL\Exception;
use FQL\Interface;
use FQL\Sql\Ast\Node\CommonTableExpressionNode;
use FQL\Stream\QueryResultStreamProvider;

/**
 * Per-build registry of Common Table Expressions.
 *
 * Holds the parsed CTE definitions plus the reference counts gathered by
 * {@see CteReferenceCounter}, and turns {@see \FQL\Sql\Ast\Expression\CteReferenceNode}
 * into ready-to-use {@see Interface\Query} instances.
 *
 * ## Resolution strategy
 *
 * No CTE is read into memory while the query is built. A CTE body runs only
 * when the outer statement reads it, through a {@see QueryResultStreamProvider}:
 * a body without JOIN or ORDER BY streams its rows straight from the source
 * file, a body with JOIN or ORDER BY returns the in-memory result it needs
 * anyway, and that result is kept for every later read.
 *
 *  - **FROM position** (`$fromPosition = true`) → a fresh Query over a
 *    {@see QueryResultStreamProvider}. The outer SELECT/WHERE/etc. are added to
 *    that fresh Query, never to the CTE body, so the body's own SELECT fields
 *    cannot collide with the outer ones.
 *  - **Referenced two or more times** (refCount ≥ 2) → one replaying provider
 *    per CTE, shared by every reference: the body runs once, its rows are kept
 *    serialized (in memory up to 8 MB, in a temporary file past it) and every
 *    reference replays them instead of parsing the source file again.
 *  - **JOIN/UNION position with a single reference** (refCount == 1) → **inline**:
 *    build the body fresh and return it directly. JOIN and UNION consume the
 *    Query opaquely (no clause-merging into it), so no collision is possible.
 *
 * Lifecycle is scoped to a single `QueryBuildingVisitor::build()` invocation —
 * no global state, no thread-safety concerns.
 *
 * A cycle guard rejects mutually recursive CTE definitions with a clear error
 * (recursive CTEs are out of MVP scope).
 */
final class CteRegistry
{
    /** @var array<string, CommonTableExpressionNode> */
    private array $definitions = [];

    /** @var array<string, int> */
    private array $referenceCounts;

    /** @var array<string, QueryResultStreamProvider> */
    private array $providers = [];

    /**
     * Cache of the CTE body Queries, keyed by CTE name.
     * Populated lazily by {@see resolve()} on the first resolution of each name
     * so {@see QueryBuildingVisitor} can attach them to the outer Query for
     * toString fidelity (WITH clause rendering) without rebuilding the bodies.
     *
     * @var array<string, Interface\Query>
     */
    private array $resolvedBodies = [];

    /** @var array<string, true> */
    private array $resolving = [];

    /**
     * @param CommonTableExpressionNode[] $commonTables  Definitions, in declaration order.
     * @param array<string, int>          $referenceCounts  Output of {@see CteReferenceCounter}.
     */
    public function __construct(array $commonTables, array $referenceCounts)
    {
        foreach ($commonTables as $cte) {
            $this->definitions[$cte->name] = $cte;
        }
        $this->referenceCounts = $referenceCounts;
    }

    public function has(string $name): bool
    {
        return isset($this->definitions[$name]);
    }

    public function referenceCount(string $name): int
    {
        return $this->referenceCounts[$name] ?? 0;
    }

    /**
     * Resolves a CTE reference into a Query — see class doc for the
     * inline-vs-provider decision matrix.
     *
     * @param callable(CommonTableExpressionNode): Interface\Query $builder
     *     Callback that builds the CTE body via the enclosing visitor (passing it
     *     in keeps this registry decoupled from {@see QueryBuildingVisitor}).
     * @param bool $fromPosition
     *     Caller-asserted requirement that the returned Query must be a fresh,
     *     clause-mergeable instance (FROM position). Single-reference JOIN/UNION
     *     callers pass `false` to opt into inline-without-cache.
     *
     * @throws Exception\QueryLogicException
     * @throws Exception\InvalidFormatException
     */
    public function resolve(string $name, callable $builder, bool $fromPosition): Interface\Query
    {
        $definition = $this->definitions[$name] ?? null;
        if ($definition === null) {
            throw new Exception\QueryLogicException(
                sprintf('CTE "%s" is not defined in the enclosing WITH clause', $name)
            );
        }

        // Cache hit — another reference to the same CTE shares its provider.
        if (isset($this->providers[$name])) {
            return $this->openProviderQuery($name);
        }

        $this->guardCycle($name);
        $this->resolving[$name] = true;
        try {
            $body = $builder($definition);
        } finally {
            unset($this->resolving[$name]);
        }
        $this->resolvedBodies[$name] ??= $body;

        if (!$fromPosition && $this->referenceCount($name) < 2) {
            // Inline path: hand back the freshly-built CTE Query directly. The caller
            // (JOIN or UNION) consumes it opaquely and never tries to merge further
            // clauses into it.
            return $body;
        }

        // Tag the stream with the CTE name so consuming Query toString renders
        // `FROM <name>` instead of a generic source. The resulting SQL round-trips
        // through the parser thanks to the WITH clause that
        // {@see QueryBuildingVisitor} attaches to the outer Query.
        $this->providers[$name] = new QueryResultStreamProvider(
            $body,
            $name,
            replay: $this->referenceCount($name) >= 2
        );
        return $this->openProviderQuery($name);
    }

    /**
     * Returns the CTE body Query if it was ever resolved,
     * or null otherwise. Used by {@see QueryBuildingVisitor} to attach CTE
     * definitions to the outer Query so toString preserves the original
     * `WITH` shape.
     */
    public function resolvedBody(string $name): ?Interface\Query
    {
        return $this->resolvedBodies[$name] ?? null;
    }

    /**
     * Anchors the Query on the stream root so the caller can chain `->as($alias)`
     * (mirroring how {@see \FQL\Query\Provider::fromFileQuery()} prepares Query
     * instances).
     */
    private function openProviderQuery(string $name): Interface\Query
    {
        return $this->providers[$name]->query()->from(Interface\Query::FROM_ALL);
    }

    private function guardCycle(string $name): void
    {
        if (isset($this->resolving[$name])) {
            throw new Exception\QueryLogicException(
                sprintf('Recursive CTE reference detected for "%s" (not supported)', $name)
            );
        }
    }
}
