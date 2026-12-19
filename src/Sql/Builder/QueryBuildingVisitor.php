<?php

namespace FQL\Sql\Builder;

use FQL\Conditions;
use FQL\Enum;
use FQL\Exception;
use FQL\Interface;
use FQL\Query;
use FQL\Exception\SourceAwareException;
use FQL\Sql\Ast\ExplainMode;
use FQL\Sql\Ast\HasSpan;
use FQL\Sql\Ast\Expression\ColumnReferenceNode;
use FQL\Sql\Ast\Expression\ConditionGroupNode;
use FQL\Sql\Ast\Expression\CteReferenceNode;
use FQL\Sql\Ast\Expression\ExpressionNode;
use FQL\Sql\Ast\Expression\FileQueryNode;
use FQL\Sql\Ast\Expression\StarNode;
use FQL\Sql\Ast\Expression\SubQueryNode;
use FQL\Sql\Ast\JoinType;
use FQL\Sql\Ast\Node\CommonTableExpressionNode;
use FQL\Sql\Ast\Node\JoinClauseNode;
use FQL\Sql\Ast\Node\SelectFieldNode;
use FQL\Sql\Ast\Node\SelectStatementNode;
use FQL\Sql\Ast\Node\UnionClauseNode;
use FQL\Sql\Parser\ParseException;
use FQL\Sql\Provider;
use FQL\Sql\Runtime\ExpressionEvaluator;

/**
 * Walks a `SelectStatementNode` AST and constructs an `Interface\Query` via the
 * fluent API, wiring the runtime expression evaluator into every non-trivial
 * SELECT / WHERE / HAVING / GROUP BY / ORDER BY clause.
 *
 * Design highlights:
 *  - Every SELECT / GROUP BY / ORDER BY clause is **stringified** via
 *    {@see ExpressionCompiler} and fed back into the fluent API (`select()`,
 *    `groupBy()`, `orderBy()`). That fluent entry point parses the string
 *    through `Sql\Provider::parseExpression()`, so the SQL and fluent paths
 *    converge on the same AST construction code — no `@internal` side door.
 *  - `SELECT *` and wildcard expansions retain their bespoke handling in
 *    `Traits\Select` (they can't be parsed as plain expressions).
 *  - **WHERE / HAVING** conditions still build {@see Conditions\ExpressionCondition}
 *    directly from the AST so complex operands resolve at runtime via the
 *    evaluator without round-tripping through a string.
 *
 * Cost of the stringify-reparse hop: roughly 50 µs per clause, paid once at
 * build time. Negligible vs. any serialisation / stream setup.
 *
 * Errors: a {@see SourceAwareException} raised while a node is being built gets
 * that node's span ({@see SourceAwareException::attachSpan()}), the innermost
 * node first — a FROM file, a SELECT field, a JOIN, a WHERE condition, an ORDER BY
 * item, the INTO target, and finally the statement itself. Nodes without a span
 * (built in code) add nothing.
 */
final class QueryBuildingVisitor
{
    private readonly CteReferenceCounter $cteCounter;

    /** Stack of CTE registries — top of stack is the currently active scope. */
    /** @var CteRegistry[] */
    private array $cteStack = [];

    public function __construct(
        private readonly ExpressionCompiler $compiler,
        private readonly FileQueryResolver $fileQueryResolver,
        private readonly ExpressionEvaluator $evaluator = new ExpressionEvaluator()
    ) {
        $this->cteCounter = new CteReferenceCounter();
    }

    /**
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    public function build(SelectStatementNode $ast): Interface\Query
    {
        return $this->buildInternal($ast, null);
    }

    /**
     * Applies the parsed AST to an existing Interface\Query instance rather than opening
     * a new stream from the FROM clause. Used by consumers who already hold a Query
     * (typically a stream->query() result) and want to extend it with SQL clauses.
     *
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    public function applyTo(SelectStatementNode $ast, Interface\Query $query): Interface\Query
    {
        return $this->buildInternal($ast, $query);
    }

    /**
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    private function buildInternal(SelectStatementNode $ast, ?Interface\Query $override): Interface\Query
    {
        $registry = null;
        if ($ast->commonTables !== []) {
            $registry = new CteRegistry(
                $ast->commonTables,
                $this->cteCounter->count($ast)
            );
            $this->cteStack[] = $registry;
        }

        try {
            $query = $this->at($ast, fn () => $this->buildBody($ast, $override));

            // Attach each referenced CTE definition to the outer Query so its
            // __toString() renders the original `WITH name AS (...) ...` shape
            // rather than a generic `FROM results(...)` form.
            // Unreferenced CTEs are skipped (they have no resolved body and
            // wouldn't appear in the original FQL run anyway).
            if ($registry !== null) {
                foreach ($ast->commonTables as $cte) {
                    $body = $registry->resolvedBody($cte->name);
                    if ($body !== null) {
                        $this->at($cte, fn () => $query->with($cte->name, $body));
                    }
                }
            }

            return $query;
        } finally {
            if ($registry !== null) {
                array_pop($this->cteStack);
            }
        }
    }

    /**
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    private function buildBody(SelectStatementNode $ast, ?Interface\Query $override): Interface\Query
    {
        $query = $override !== null
            ? $this->applyFromOntoExisting($ast, $override)
            : $this->buildSource($ast);

        if ($ast->describe) {
            return $query->describe();
        }

        if ($ast->explain === ExplainMode::EXPLAIN) {
            $query->explain();
        } elseif ($ast->explain === ExplainMode::EXPLAIN_ANALYZE) {
            $query->explainAnalyze();
        }

        if ($ast->distinct) {
            $query->distinct();
        }

        $this->applyFields($query, $ast->fields);

        foreach ($ast->joins as $join) {
            $this->at($join, fn () => $this->applyJoin($query, $join));
        }

        $where = $ast->where;
        if ($where !== null) {
            $this->at($where, fn () => $query->addWhereConditions($this->buildWhereGroup($where->conditions)));
        }

        if ($ast->groupBy !== null) {
            foreach ($ast->groupBy->fields as $field) {
                $this->at($field, fn () => $query->groupBy($this->renderForFluent($field)));
            }
        }

        $having = $ast->having;
        if ($having !== null) {
            $this->at($having, fn () => $query->addHavingConditions($this->buildHavingGroup($having->conditions)));
        }

        if ($ast->orderBy !== null) {
            foreach ($ast->orderBy->items as $item) {
                $this->at($item, fn () => $query->orderBy(
                    $this->renderForFluent($item->expression),
                    $item->direction
                ));
            }
        }

        $limit = $ast->limit;
        if ($limit !== null) {
            $this->at($limit, function () use ($query, $limit): void {
                if ($limit->limit > 0) {
                    $query->limit($limit->limit, $limit->offset);
                } elseif ($limit->offset !== null) {
                    $query->offset($limit->offset);
                }
            });
        }

        $into = $ast->into;
        if ($into !== null) {
            $this->at($into->target, function () use ($query, $into): void {
                $fileQuery = $this->fileQueryResolver->resolve($into->target->fileQuery, mustExist: false);
                $query->into($fileQuery);
            });
        }

        foreach ($this->flattenUnions($ast->unions) as $union) {
            $this->at($union, function () use ($query, $union): void {
                $rhs = $this->build($union->query);
                $union->all ? $query->unionAll($rhs) : $query->union($rhs);
            });
        }

        return $query;
    }

    /**
     * The parser reads `A UNION ALL B UNION C` right-recursively: the statement after
     * a UNION takes the UNIONs that follow it, so the AST is `A UNION ALL (B UNION C)`.
     * Set operations apply left to right — `(A UNION ALL B) UNION C`, as the fluent
     * `->unionAll()->union()` chain builds it — so the chain is flattened into one
     * list of branches on the outer Query, which deduplicates them in that order.
     *
     * A branch that opens its own WITH keeps the UNIONs after it, since they may
     * read its CTEs.
     *
     * @param UnionClauseNode[] $unions
     * @return UnionClauseNode[]
     */
    private function flattenUnions(array $unions): array
    {
        $flat = [];
        foreach ($unions as $union) {
            $branch = $union->query;
            if ($branch->unions === [] || $branch->commonTables !== []) {
                $flat[] = $union;
                continue;
            }
            $flat[] = new UnionClauseNode($branch->withUnions([]), $union->all, $union->position, $union->span);
            array_push($flat, ...$this->flattenUnions($branch->unions));
        }
        return $flat;
    }

    /**
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    private function buildSource(SelectStatementNode $ast): Interface\Query
    {
        if ($ast->from === null) {
            throw new Exception\QueryLogicException(
                'FROM clause is required for a stand-alone build();'
                . ' use applyTo($existingQuery) for FROM-less SQL fragments'
            );
        }
        // `FROM *` / `FROM SHOP.ITEM` (no `format(file)` prefix) only navigate inside
        // an already-open stream — there is nothing to open in a stand-alone build.
        $source = $ast->from->source;
        if ($source instanceof FileQueryNode && $source->fileQuery->file === null) {
            $span = $source->span();
            $exception = new Exception\QueryLogicException(
                sprintf(
                    'FROM source "%s" does not name a file; use format(path)%s for a stand-alone'
                    . ' build() or applyTo($existingQuery) to query an already-open stream',
                    $source->raw,
                    $source->fileQuery->query !== null ? '.' . $source->fileQuery->query : ''
                )
            );
            throw $span !== null ? $exception->attachSpan($span) : $exception;
        }
        // FROM position needs a fresh Query over a CTE reference — the outer
        // SELECT/WHERE/etc are merged into the returned Query, and an inline CTE body
        // would leave its own SELECT fields on the same instance (collision risk).
        // The fresh Query reads the CTE lazily, so nothing is buffered here.
        $from = $ast->from;
        return $this->at($from, function () use ($from): Interface\Query {
            $query = $this->resolveSource($from->source, fromContext: true);
            if ($from->alias !== null) {
                // A file without a path inside it (`json(a.json) AS p`) opens with no
                // FROM, so as() would alias a SELECT field; its FROM is the whole file.
                if ($from->source instanceof FileQueryNode && $from->source->fileQuery->query === null) {
                    $query->from(Interface\Query::FROM_ALL);
                }
                $query->as($from->alias);
            }
            return $query;
        });
    }

    /**
     * Converts a FROM/JOIN source expression node into a Query instance.
     * Single point of truth for {@see SubQueryNode} / {@see FileQueryNode} /
     * {@see CteReferenceNode} resolution.
     *
     * @param bool $fromContext True when the resolved Query will receive further
     *                          clause-merging from the outer statement (FROM
     *                          position). False for JOIN/UNION consumption where
     *                          the Query is treated opaquely. Controls the CTE
     *                          inline-vs-provider strategy.
     *
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    private function resolveSource(ExpressionNode $node, bool $fromContext): Interface\Query
    {
        return $this->at($node, fn (): Interface\Query => $this->resolveSourceNode($node, $fromContext));
    }

    /**
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    private function resolveSourceNode(ExpressionNode $node, bool $fromContext): Interface\Query
    {
        if ($node instanceof CteReferenceNode) {
            return $this->resolveCteReference($node, $fromContext);
        }
        if ($node instanceof SubQueryNode) {
            if ($fromContext) {
                // The parser rejects this; guards ASTs assembled or edited in code.
                throw new Exception\QueryLogicException(
                    \FQL\Sql\Parser\FromClauseParser::FROM_SUBQUERY_REASON
                );
            }
            return $this->build($node->query);
        }
        if ($node instanceof FileQueryNode) {
            $fileQuery = $this->fileQueryResolver->resolve($node->fileQuery, mustExist: true);
            return Query\Provider::fromFileQuery((string) $fileQuery);
        }
        throw new Exception\QueryLogicException(
            sprintf('Unsupported source node: %s', get_class($node))
        );
    }

    /**
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    private function resolveCteReference(CteReferenceNode $node, bool $fromContext): Interface\Query
    {
        // Walk the CTE scope stack from innermost outwards.
        for ($i = count($this->cteStack) - 1; $i >= 0; $i--) {
            $registry = $this->cteStack[$i];
            if ($registry->has($node->name)) {
                return $registry->resolve(
                    $node->name,
                    fn (CommonTableExpressionNode $cte) => $this->build($cte->query),
                    $fromContext
                );
            }
        }
        throw new Exception\QueryLogicException(
            sprintf('CTE "%s" is not defined in any enclosing WITH clause', $node->name)
        );
    }

    /**
     * When applying to an existing Query, FROM navigates deeper into the already-open
     * source rather than opening a new stream.
     */
    private function applyFromOntoExisting(SelectStatementNode $ast, Interface\Query $query): Interface\Query
    {
        if ($ast->from === null) {
            return $query;
        }
        $source = $ast->from->source;
        if ($source instanceof FileQueryNode && $source->fileQuery->query !== null) {
            $query->from($source->fileQuery->query);
        }
        if ($ast->from->alias !== null) {
            $query->as($ast->from->alias);
        }
        return $query;
    }

    /**
     * @param SelectFieldNode[] $fields
     * @throws Exception\SelectException
     */
    private function applyFields(Interface\Query $query, array $fields): void
    {
        foreach ($fields as $field) {
            $this->at($field, fn () => $this->applyField($query, $field));
        }
    }

    /**
     * @throws Exception\SelectException
     */
    private function applyField(Interface\Query $query, SelectFieldNode $field): void
    {
        if ($field->excluded) {
            $query->exclude($this->fieldString($field->expression));
            return;
        }

        $expression = $field->expression;

        if ($expression instanceof StarNode) {
            $query->selectAll();
            if ($field->alias !== null) {
                $query->as($field->alias);
            }
            return;
        }

        // Stringify the AST and hand it to the fluent select() — that path
        // now parses SQL expression strings into AST internally, so there's
        // a single entry point for both the SQL builder and user fluent code.
        $rendered = $this->renderForFluent($expression);
        if ($field->alias !== null) {
            $query->select($rendered . ' ' . Interface\Query::AS . ' ' . $field->alias);
        } else {
            $query->select($rendered);
        }
    }

    /**
     * @throws Exception\InvalidFormatException
     * @throws Exception\FileNotFoundException
     */
    private function applyJoin(Interface\Query $query, JoinClauseNode $join): void
    {
        // JOIN consumes the source Query opaquely (no clause-merging), so single-
        // reference CTEs can be resolved inline. Multi-reference CTEs share one
        // lazy provider — the registry decides per refCount.
        $joinSource = $this->resolveSource($join->source, fromContext: false);

        match ($join->type) {
            JoinType::INNER => $query->innerJoin($joinSource, $join->alias),
            JoinType::LEFT => $query->leftJoin($joinSource, $join->alias),
            JoinType::RIGHT => $query->rightJoin($joinSource, $join->alias),
            JoinType::FULL => $query->fullJoin($joinSource, $join->alias),
        };

        // The whole ON condition, evaluated against the joined rows.
        $query->on($join->on);
    }

    private function buildWhereGroup(ConditionGroupNode $node): Conditions\WhereConditionGroup
    {
        $root = new Conditions\WhereConditionGroup();
        $this->populateConditionGroup($root, $node);
        return $root;
    }

    private function buildHavingGroup(ConditionGroupNode $node): Conditions\HavingConditionGroup
    {
        $root = new Conditions\HavingConditionGroup();
        $this->populateConditionGroup($root, $node);
        return $root;
    }

    private function populateConditionGroup(
        Conditions\GroupCondition $target,
        ConditionGroupNode $astGroup
    ): void {
        foreach ($astGroup->entries as $entry) {
            $logical = $entry['logical'];
            $condition = $entry['condition'];
            if ($condition instanceof ConditionGroupNode) {
                $nested = new Conditions\GroupCondition($logical, $target);
                $target->addCondition($logical, $nested);
                $this->populateConditionGroup($nested, $condition);
                continue;
            }
            // Always build ExpressionCondition so complex operands (function calls,
            // arithmetic) resolve at runtime via the evaluator. Plain-column
            // equality still works: evaluator reduces ColumnReferenceNode → value.
            $this->at($condition, fn () => $target->addCondition($logical, new Conditions\ExpressionCondition(
                $logical,
                $condition->left,
                $condition->operator,
                $condition->right,
                $this->evaluator
            )));
        }
    }

    /**
     * Renders an expression for the fluent select(), groupBy() and orderBy(), which parse
     * the string again. When that parse fails they take the whole string as one column
     * name (for a field literally named `group`), so an expression that does not survive
     * the round trip would select a missing column and give NULL in every row. A column
     * is not checked: that fallback is what it relies on.
     *
     * @throws Exception\QueryLogicException when the rendered expression does not parse
     */
    private function renderForFluent(ExpressionNode $node): string
    {
        $rendered = $this->compiler->renderExpression($node);
        if (!$node instanceof ColumnReferenceNode) {
            try {
                Provider::parseExpression($rendered);
            } catch (ParseException $exception) {
                throw new Exception\QueryLogicException(
                    sprintf('Cannot rebuild expression "%s": %s', $rendered, $exception->getMessage()),
                    0,
                    $exception
                );
            }
        }
        return $rendered;
    }

    /**
     * Produces the textual field identifier for an expression used where the Query API
     * expects a string (JOIN ON field, excluded field names).
     */
    private function fieldString(ExpressionNode $node): string
    {
        if ($node instanceof ColumnReferenceNode) {
            return $node->name;
        }
        return $this->compiler->renderExpression($node);
    }

    /**
     * Runs `$build` and ties a {@see SourceAwareException} it throws to `$node`'s span,
     * unless an inner node already did. The same exception is re-thrown (class,
     * message and previous unchanged).
     *
     * @template T
     * @param \Closure(): T $build
     * @return T
     */
    private function at(object $node, \Closure $build): mixed
    {
        try {
            return $build();
        } catch (SourceAwareException $exception) {
            $span = $node instanceof HasSpan ? $node->span() : null;
            if ($span !== null) {
                $exception->attachSpan($span);
            }
            throw $exception;
        }
    }
}
