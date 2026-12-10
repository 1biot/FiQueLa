<?php

namespace FQL\Sql\Parser;

use FQL\Sql\Ast\ExplainMode;
use FQL\Sql\Ast\Node\CommonTableExpressionNode;
use FQL\Sql\Ast\Node\FromClauseNode;
use FQL\Sql\Ast\Node\GroupByClauseNode;
use FQL\Sql\Ast\Node\HavingClauseNode;
use FQL\Sql\Ast\Node\IntoClauseNode;
use FQL\Sql\Ast\Node\JoinClauseNode;
use FQL\Sql\Ast\Node\LimitClauseNode;
use FQL\Sql\Ast\Node\OrderByClauseNode;
use FQL\Sql\Ast\Node\SelectFieldNode;
use FQL\Sql\Ast\Node\SelectStatementNode;
use FQL\Sql\Ast\Node\UnionClauseNode;
use FQL\Sql\Ast\Node\WhereClauseNode;
use FQL\Sql\Token\Position;
use FQL\Sql\Token\Span;
use FQL\Sql\Token\TokenStream;
use FQL\Sql\Token\TokenType;

/**
 * Top-level recursive-descent parser that assembles a SelectStatementNode from a
 * stream of tokens. Delegates each clause to a dedicated clause parser.
 *
 * The implementation reads clauses in whatever order they appear (mirroring the
 * legacy parser), which tolerates minor grammar flexibility while the clause parsers
 * themselves enforce internal structure.
 */
final class StatementParser
{
    /** Clauses a statement has at most once: token type => clause name for the error. */
    private const SINGLE_CLAUSES = [
        'KEYWORD_FROM' => 'FROM',
        'KEYWORD_WHERE' => 'WHERE',
        'KEYWORD_GROUP' => 'GROUP BY',
        'KEYWORD_HAVING' => 'HAVING',
        'KEYWORD_ORDER' => 'ORDER BY',
        'KEYWORD_LIMIT' => 'LIMIT',
        'KEYWORD_OFFSET' => 'OFFSET',
        'KEYWORD_INTO' => 'INTO',
    ];

    public function __construct(
        private readonly SelectClauseParser $selectParser,
        private readonly FromClauseParser $fromParser,
        private readonly JoinClauseParser $joinParser,
        private readonly WhereClauseParser $whereParser,
        private readonly HavingClauseParser $havingParser,
        private readonly GroupByClauseParser $groupByParser,
        private readonly OrderByClauseParser $orderByParser,
        private readonly LimitOffsetParser $limitParser,
        private readonly UnionParser $unionParser,
        private readonly IntoParser $intoParser,
        private readonly WithClauseParser $withParser
    ) {
    }

    /**
     * Parses a single SELECT/DESCRIBE (optionally prefixed by EXPLAIN) statement.
     * Stops at `)` (subquery terminator), end of stream, or when no further clause tokens
     * are recognised.
     *
     * @throws ParseException
     */
    public function parse(TokenStream $stream): SelectStatementNode
    {
        $startToken = $stream->peek();
        $startPosition = $startToken->position;

        $explain = ExplainMode::NONE;
        if ($stream->consumeIf(TokenType::KEYWORD_EXPLAIN) !== null) {
            $explain = $stream->consumeIf(TokenType::KEYWORD_ANALYZE) !== null
                ? ExplainMode::EXPLAIN_ANALYZE
                : ExplainMode::EXPLAIN;
        }

        // DESCRIBE statement: DESCRIBE <source> — has no field list.
        $describeToken = $stream->consumeIf(TokenType::KEYWORD_DESCRIBE);
        if ($describeToken !== null) {
            $from = $this->fromParser->parseClause($stream, $describeToken);
            if (!$stream->isAtEnd() && $stream->peekType() !== TokenType::PAREN_CLOSE) {
                throw ParseException::unsupported(
                    $stream->peek(),
                    'DESCRIBE takes only a source: it describes every row of it, without other clauses',
                    'DESCRIBE statement'
                );
            }
            return $this->buildStatement(
                position: $startPosition,
                span: $stream->spanFrom($startToken),
                from: $from,
                fields: [],
                distinct: false,
                describe: true,
                explain: $explain
            );
        }

        // WITH [RECURSIVE] cte AS (...) [, ...] — must precede SELECT and is
        // forbidden in combination with DESCRIBE (DESCRIBE returned above).
        /** @var CommonTableExpressionNode[] $commonTables */
        $commonTables = [];
        $outerKnownCtes = $this->fromParser->getKnownCteNames();
        $withToken = $stream->consumeIf(TokenType::KEYWORD_WITH);
        if ($withToken !== null) {
            $commonTables = $this->withParser->parseClause($stream, $withToken);
            $cteNames = [];
            foreach ($commonTables as $cte) {
                $cteNames[] = $cte->name;
            }
            $this->fromParser->setKnownCteNames(array_merge($outerKnownCtes, $cteNames));
        }

        try {
            $selectKeyword = $stream->expect(TokenType::KEYWORD_SELECT);
            $selectResult = $this->selectParser->parseClause($stream, $selectKeyword);
            $fields = $selectResult['fields'];
            $distinct = $selectResult['distinct'];

            $from = null;
            /** @var JoinClauseNode[] $joins */
            $joins = [];
            $where = null;
            $groupBy = null;
            $having = null;
            $orderBy = null;
            $limit = null;
            $into = null;
            /** @var UnionClauseNode[] $unions */
            $unions = [];
            // Type of the clause keyword parsed last; LIMIT and OFFSET written next to each
            // other merge into one span.
            $lastClause = null;

            // Clauses a statement has only once, by name; a second one is a parse error
            // instead of silently replacing the first.
            /** @var array<string, true> $seen */
            $seen = [];

            while (!$stream->isAtEnd() && $stream->peekType() !== TokenType::PAREN_CLOSE) {
                $peek = $stream->peek();
                $previousClause = $lastClause;
                $lastClause = $peek->type;
                $clause = self::SINGLE_CLAUSES[$peek->type->value] ?? null;
                if ($clause !== null) {
                    if (isset($seen[$clause])) {
                        throw ParseException::duplicateClause($peek, $clause);
                    }
                    $seen[$clause] = true;
                }
                switch ($peek->type) {
                    case TokenType::KEYWORD_FROM:
                        $stream->consume();
                        $from = $this->fromParser->parseClause($stream, $peek);
                        break;

                    case TokenType::KEYWORD_INNER:
                    case TokenType::KEYWORD_LEFT:
                    case TokenType::KEYWORD_RIGHT:
                    case TokenType::KEYWORD_FULL:
                    case TokenType::KEYWORD_JOIN:
                        $stream->consume();
                        $joins[] = $this->joinParser->parseClause($stream, $peek);
                        break;

                    case TokenType::KEYWORD_WHERE:
                        $stream->consume();
                        $where = $this->whereParser->parseClause($stream, $peek);
                        break;

                    case TokenType::KEYWORD_GROUP:
                        $stream->consume();
                        $groupBy = $this->groupByParser->parseClause($stream, $peek);
                        break;

                    case TokenType::KEYWORD_HAVING:
                        $stream->consume();
                        $having = $this->havingParser->parseClause($stream, $peek);
                        break;

                    case TokenType::KEYWORD_ORDER:
                        $stream->consume();
                        $orderBy = $this->orderByParser->parseClause($stream, $peek);
                        break;

                    case TokenType::KEYWORD_LIMIT:
                        $stream->consume();
                        $parsed = $this->limitParser->parseLimit($stream, $peek->position);
                        if ($parsed->offset !== null) {
                            // `LIMIT 10, 5` sets the offset as well.
                            if (isset($seen['OFFSET'])) {
                                throw ParseException::duplicateClause($peek, 'OFFSET');
                            }
                            $seen['OFFSET'] = true;
                        }
                        // Preserve an offset that arrived via a preceding standalone
                        // OFFSET clause — `OFFSET 5 LIMIT 10` used to silently lose
                        // the offset because parseLimit returned a fresh node with
                        // offset = null that overwrote the merged one.
                        $limit = $limit !== null && $limit->offset !== null && $parsed->offset === null
                            ? new LimitClauseNode(
                                $parsed->limit,
                                $limit->offset,
                                $parsed->position,
                                self::mergeSpans($limit, $parsed->span, $previousClause)
                            )
                            : $parsed;
                        break;

                    case TokenType::KEYWORD_OFFSET:
                        $stream->consume();
                        $offset = $this->limitParser->parseOffset($stream);
                        $limit = $this->mergeOffset(
                            $limit,
                            $offset,
                            $peek->position,
                            $stream->spanFrom($peek),
                            $previousClause
                        );
                        break;

                    case TokenType::KEYWORD_INTO:
                        $stream->consume();
                        $into = $this->intoParser->parseClause($stream, $peek);
                        break;

                    case TokenType::KEYWORD_UNION:
                        $stream->consume();
                        $unions[] = $this->unionParser->parseClause($stream, $peek);
                        // After UNION we break out of the loop — subsequent clauses (if any)
                        // belong to the right-hand side of the UNION, which is already parsed.
                        break 2;

                    default:
                        throw ParseException::context($peek, 'statement (unexpected token)');
                }
            }

            // FROM is optional at parse time: a FROM-less SELECT is valid input for
            // `Compiler::applyTo($existingQuery)`, where the outer stream is already open.
            // The builder enforces the presence of FROM for full `build()` consumers.
            return $this->buildStatement(
                position: $startPosition,
                span: $stream->spanFrom($startToken),
                from: $from,
                fields: $fields,
                distinct: $distinct,
                joins: $joins,
                where: $where,
                groupBy: $groupBy,
                having: $having,
                orderBy: $orderBy,
                limit: $limit,
                unions: $unions,
                into: $into,
                describe: false,
                explain: $explain,
                commonTables: $commonTables
            );
        } finally {
            // Pop the CTE scope opened above so sibling statements (UNION RHS,
            // sub-parsers reusing this instance) see the outer parent scope.
            if ($withToken !== null) {
                $this->fromParser->setKnownCteNames($outerKnownCtes);
            }
        }
    }

    /**
     * @param SelectFieldNode[]              $fields
     * @param JoinClauseNode[]               $joins
     * @param UnionClauseNode[]              $unions
     * @param CommonTableExpressionNode[]    $commonTables
     */
    private function buildStatement(
        Position $position,
        Span $span,
        ?FromClauseNode $from,
        array $fields,
        bool $distinct,
        array $joins = [],
        ?WhereClauseNode $where = null,
        ?GroupByClauseNode $groupBy = null,
        ?HavingClauseNode $having = null,
        ?OrderByClauseNode $orderBy = null,
        ?LimitClauseNode $limit = null,
        array $unions = [],
        ?IntoClauseNode $into = null,
        bool $describe = false,
        ExplainMode $explain = ExplainMode::NONE,
        array $commonTables = []
    ): SelectStatementNode {
        return new SelectStatementNode(
            from: $from,
            fields: $fields,
            distinct: $distinct,
            joins: $joins,
            where: $where,
            groupBy: $groupBy,
            having: $having,
            orderBy: $orderBy,
            limit: $limit,
            unions: $unions,
            into: $into,
            describe: $describe,
            explain: $explain,
            position: $position,
            commonTables: $commonTables,
            span: $span
        );
    }

    private function mergeOffset(
        ?LimitClauseNode $limit,
        int $offset,
        Position $position,
        Span $offsetSpan,
        ?TokenType $previousClause
    ): LimitClauseNode {
        if ($limit === null) {
            // Bare OFFSET without LIMIT — retain zero limit; consumers treat non-zero
            // offsets as the dominant constraint.
            return new LimitClauseNode(0, $offset, $position, $offsetSpan);
        }
        return new LimitClauseNode(
            $limit->limit,
            $offset,
            $limit->position,
            self::mergeSpans($limit, $offsetSpan, $previousClause)
        );
    }

    /**
     * Span of a LIMIT merged from a LIMIT and an OFFSET clause: both parts when they are
     * written next to each other (`LIMIT 10 OFFSET 5`, `OFFSET 5 LIMIT 10`), otherwise
     * only the part parsed last (another clause lies between them).
     */
    private static function mergeSpans(LimitClauseNode $earlier, ?Span $later, ?TokenType $previousClause): ?Span
    {
        $adjacent = $previousClause === TokenType::KEYWORD_LIMIT || $previousClause === TokenType::KEYWORD_OFFSET;
        if ($later === null || !$adjacent || $earlier->span === null) {
            return $later;
        }
        return new Span(min($earlier->span->start, $later->start), max($earlier->span->end, $later->end));
    }
}
