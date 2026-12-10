<?php

namespace FQL\Sql\Formatter;

use FQL\Sql\Ast\Expression\CteReferenceNode;
use FQL\Sql\Ast\Expression\ExpressionNode;
use FQL\Sql\Ast\Expression\FileQueryNode;
use FQL\Sql\Ast\Expression\SubQueryNode;
use FQL\Sql\Ast\ExplainMode;
use FQL\Sql\Ast\JoinType;
use FQL\Sql\Ast\Node\CommonTableExpressionNode;
use FQL\Sql\Ast\Node\JoinClauseNode;
use FQL\Sql\Ast\Node\SelectFieldNode;
use FQL\Sql\Ast\Node\SelectStatementNode;
use FQL\Sql\Parser\Parser;
use FQL\Sql\Printer\FqlPrinter;
use FQL\Sql\Printer\KeywordCase;
use FQL\Sql\Token\Span;
use FQL\Sql\Token\Tokenizer;
use FQL\Sql\Token\TokenStream;
use FQL\Sql\Token\TokenType;

/**
 * Pretty-prints an FQL AST back to a human-readable SQL source string.
 *
 * Designed primarily for debugging, code generation, and CLI / editor integrations.
 * The formatter is AST-level: whitespace from the original input is not preserved.
 * {@see format()} keeps the comments, each next to the line it belonged to: a comment
 * on its own line stays on its own line before the clause or field that follows it
 * (or after the query when nothing follows), a comment after code moves to the end of
 * that clause's or field's line, after its comma. For verbatim echo use
 * {@see \FQL\Sql\Highlighter\ThemedHighlighter}; to edit a query while keeping its
 * layout use {@see \FQL\Sql\Printer\SourcePrinter}.
 *
 * Expressions, conditions and sources are written by {@see FqlPrinter}, so the output
 * parses back to the same query (backticked identifiers, literals and operators kept).
 */
/**
 * @phpstan-type CommentEntry array{start: int, text: string, line: bool, ownLine: bool}
 * @phpstan-type Unit array{text: string, span: ?Span, suffix: string, before: list<CommentEntry>, after: list<CommentEntry>}
 */
final class SqlFormatter
{
    private readonly FqlPrinter $printer;

    public function __construct(private readonly FormatterOptions $options = new FormatterOptions())
    {
        $this->printer = new FqlPrinter($options->uppercaseKeywords ? KeywordCase::UPPER : KeywordCase::LOWER);
    }

    public function format(string $sql): string
    {
        $tokens = (new Tokenizer())->tokenize($sql);
        $ast = Parser::create()->parse(new TokenStream($tokens));
        $comments = new Comments($tokens);
        return $this->statement($ast, 0, $comments->isEmpty() ? null : $comments, true);
    }

    public function formatStatement(SelectStatementNode $ast, int $depth = 0): string
    {
        return $this->statement($ast, $depth, null, false);
    }

    /**
     * @param bool $outermost the whole query: comments before and after the statement are its own
     */
    private function statement(SelectStatementNode $ast, int $depth, ?Comments $comments, bool $outermost): string
    {
        $ind = str_repeat($this->options->indent, $depth);
        // Nested statements (CTE bodies, subqueries, UNION parts) take their comments while
        // the units are built; this statement gets the rest of its range.
        $units = $this->units($ast, $depth, $comments);
        $end = [];
        if ($comments !== null && ($outermost || $ast->span !== null)) {
            $taken = $outermost
                ? $comments->take(0, PHP_INT_MAX)
                : $comments->take($ast->span->start ?? 0, $ast->span->end ?? 0);
            $end = $this->attach($units, $taken);
        }

        $lines = [];
        foreach ($units as $unit) {
            $indent = substr($unit['text'], 0, strspn($unit['text'], " \t"));
            foreach ($unit['before'] as $comment) {
                $lines[] = $indent . $comment['text'];
            }
            $text = $unit['text'] . $unit['suffix'];
            $afterLineComment = false;
            foreach ($unit['after'] as $comment) {
                $text .= ($afterLineComment ? $this->options->newline . $indent : ' ') . $comment['text'];
                $afterLineComment = $comment['line'];
            }
            $lines[] = $text;
        }
        foreach ($end as $comment) {
            $lines[] = $ind . $comment['text'];
        }

        return implode($this->options->newline, $lines);
    }

    /**
     * The lines of a statement: each clause, and each SELECT field when fields are
     * written one per line, with the span of its text in the source.
     *
     * @return list<Unit>
     */
    private function units(SelectStatementNode $ast, int $depth, ?Comments $comments): array
    {
        $ind = str_repeat($this->options->indent, $depth);
        $fieldInd = $ind . $this->options->indent;
        $span = $ast->span;
        $token = static fn (int $from, TokenType ...$types): ?\FQL\Sql\Token\Token
            => $comments !== null && $span !== null ? $comments->firstToken($from, $span->end, ...$types) : null;
        $tokenSpan = static fn (?\FQL\Sql\Token\Token $t): ?Span
            => $t !== null ? new Span($t->position->offset, $t->position->offset + $t->length) : null;

        $units = [];

        if ($ast->explain !== ExplainMode::NONE) {
            $explain = $token($span->start ?? 0, TokenType::KEYWORD_EXPLAIN);
            $units[] = self::unit(
                $ind . $this->kw($ast->explain === ExplainMode::EXPLAIN ? 'EXPLAIN' : 'EXPLAIN ANALYZE'),
                $tokenSpan($explain)
            );
        }

        if ($ast->describe) {
            $from = $this->renderSource($ast->from?->source, $depth, $comments);
            $units[] = self::unit($ind . $this->kw('DESCRIBE') . ' ' . $from, $span);
            return $units;
        }

        $selectFrom = $span->start ?? 0;
        if ($ast->commonTables !== []) {
            $with = $token($selectFrom, TokenType::KEYWORD_WITH);
            $last = $ast->commonTables[count($ast->commonTables) - 1]->span;
            $units[] = self::unit(
                $this->renderWithClause($ast->commonTables, $depth, $comments),
                $with !== null && $last !== null ? new Span($with->position->offset, $last->end) : null
            );
            $selectFrom = $last->end ?? $selectFrom;
        }

        $select = $tokenSpan($token($selectFrom, TokenType::KEYWORD_SELECT));
        $lastField = $ast->fields !== [] ? $ast->fields[count($ast->fields) - 1]->span : null;
        if ($this->options->fieldsPerLine && count($ast->fields) > 1) {
            $header = $this->kw('SELECT') . ($ast->distinct ? ' ' . $this->kw('DISTINCT') : '');
            $distinct = $ast->distinct && $select !== null
                ? $tokenSpan($token($select->end, TokenType::KEYWORD_DISTINCT))
                : null;
            $units[] = self::unit($ind . $header, $select !== null ? new Span($select->start, ($distinct ?? $select)->end) : null);
            foreach ($ast->fields as $index => $field) {
                $units[] = self::unit(
                    $fieldInd . $this->renderSelectField($field),
                    $field->span,
                    $index < count($ast->fields) - 1 ? ',' : ''
                );
            }
        } else {
            $units[] = self::unit(
                $ind . $this->renderSelectHeader($ast, $fieldInd),
                $select !== null ? new Span($select->start, max($select->end, $lastField->end ?? 0)) : null
            );
        }

        if ($ast->from !== null) {
            $source = $this->renderSource($ast->from->source, $depth, $comments);
            $aliasSuffix = $ast->from->alias !== null
                ? ' ' . $this->kw('AS') . ' ' . self::quoteAliasIfNeeded($ast->from->alias)
                : '';
            $units[] = self::unit($ind . $this->kw('FROM') . ' ' . $source . $aliasSuffix, $ast->from->span);
        }

        foreach ($ast->joins as $join) {
            $units[] = self::unit($ind . $this->renderJoin($join, $depth, $comments), $join->span);
        }

        if ($ast->where !== null) {
            $units[] = self::unit(
                $ind . $this->kw('WHERE') . ' ' . $this->printer->print($ast->where->conditions),
                $ast->where->span
            );
        }

        if ($ast->groupBy !== null) {
            $parts = array_map(
                fn (ExpressionNode $n): string => $this->printer->print($n),
                $ast->groupBy->fields
            );
            $units[] = self::unit($ind . $this->kw('GROUP BY') . ' ' . implode(', ', $parts), $ast->groupBy->span);
        }

        if ($ast->having !== null) {
            $units[] = self::unit(
                $ind . $this->kw('HAVING') . ' ' . $this->printer->print($ast->having->conditions),
                $ast->having->span
            );
        }

        if ($ast->orderBy !== null) {
            $parts = [];
            foreach ($ast->orderBy->items as $item) {
                $dir = strtoupper($item->direction->value);
                $parts[] = $this->printer->print($item->expression) . ' ' . $this->kw($dir);
            }
            $units[] = self::unit($ind . $this->kw('ORDER BY') . ' ' . implode(', ', $parts), $ast->orderBy->span);
        }

        if ($ast->limit !== null) {
            $limit = $ind . $this->kw('LIMIT') . ' ' . $ast->limit->limit;
            if ($ast->limit->offset !== null) {
                $limit .= ' ' . $this->kw('OFFSET') . ' ' . $ast->limit->offset;
            }
            $units[] = self::unit($limit, $ast->limit->span);
        }

        if ($ast->into !== null) {
            $units[] = self::unit($ind . $this->kw('INTO') . ' ' . $this->printer->print($ast->into->target), $ast->into->span);
        }

        foreach ($ast->unions as $union) {
            $querySpan = $union->query->span;
            $keyword = $union->span !== null
                ? $tokenSpan($token($union->span->start, $union->all ? TokenType::KEYWORD_ALL : TokenType::KEYWORD_UNION))
                : null;
            $units[] = self::unit($ind . $this->kw($union->all ? 'UNION ALL' : 'UNION'), $keyword !== null && $union->span !== null
                ? new Span($union->span->start, $keyword->end)
                : null);
            $units[] = self::unit($this->statement($union->query, $depth, $comments, false), $querySpan);
        }

        return $units;
    }

    /**
     * @return Unit
     */
    private static function unit(string $text, ?Span $span, string $suffix = ''): array
    {
        return ['text' => $text, 'span' => $span, 'suffix' => $suffix, 'before' => [], 'after' => []];
    }

    /**
     * Gives each comment to a line: a comment on its own line goes before the first
     * line it precedes in the source (or after the line it lies inside of), a comment
     * after code goes after the line of that code. Returns the comments left after
     * the last line.
     *
     * @param list<Unit> $units
     * @param list<CommentEntry> $comments
     * @return list<CommentEntry>
     */
    private function attach(array &$units, array $comments): array
    {
        // Indexes of the units with a span, by their position in the source.
        $starts = [];
        foreach ($units as $index => $unit) {
            if ($unit['span'] !== null) {
                $starts[$index] = $unit['span']->start;
            }
        }
        asort($starts);
        $order = array_keys($starts);

        $end = [];
        foreach ($comments as $comment) {
            $offset = $comment['start'];
            $target = null;
            $before = false;
            if ($comment['ownLine']) {
                foreach ($order as $index) {
                    $span = $units[$index]['span'];
                    if ($span !== null && $span->end > $offset) {
                        $target = $index;
                        $before = $span->start > $offset;
                        break;
                    }
                }
            } else {
                foreach ($order as $index) {
                    if (($units[$index]['span']->start ?? PHP_INT_MAX) > $offset) {
                        break;
                    }
                    $target = $index;
                }
                if ($target === null && $order !== []) {
                    $target = $order[0];
                    $before = true;
                }
            }
            if ($target === null) {
                $end[] = $comment;
            } else {
                $units[$target][$before ? 'before' : 'after'][] = $comment;
            }
        }
        return $end;
    }

    private function renderSelectHeader(SelectStatementNode $ast, string $fieldInd): string
    {
        $header = $this->kw('SELECT');
        if ($ast->distinct) {
            $header .= ' ' . $this->kw('DISTINCT');
        }

        if ($ast->fields === []) {
            return $header . ' *';
        }

        $renderedFields = array_map(
            fn (SelectFieldNode $f): string => $this->renderSelectField($f),
            $ast->fields
        );

        if (!$this->options->fieldsPerLine || count($renderedFields) === 1) {
            return $header . ' ' . implode(', ', $renderedFields);
        }

        $sep = ',' . $this->options->newline . $fieldInd;
        return $header . $this->options->newline . $fieldInd . implode($sep, $renderedFields);
    }

    private function renderSelectField(SelectFieldNode $field): string
    {
        $prefix = $field->excluded ? $this->kw('EXCLUDE') . ' ' : '';
        $expr = $this->printer->print($field->expression);
        if ($field->alias !== null) {
            $expr .= ' ' . $this->kw('AS') . ' ' . self::quoteAliasIfNeeded($field->alias);
        }
        return $prefix . $expr;
    }

    /**
     * Wraps aliases the tokenizer would not read as one plain identifier (spaces,
     * diacritics, keywords, …) in backticks so the formatted SQL is re-parseable.
     */
    private static function quoteAliasIfNeeded(string $alias): string
    {
        return $alias === '' ? '' : FqlPrinter::identifier($alias);
    }

    private function renderSource(?ExpressionNode $source, int $depth, ?Comments $comments = null): string
    {
        if ($source instanceof SubQueryNode) {
            $inner = $this->statement($source->query, $depth + 1, $comments, false);
            return '(' . $this->options->newline . $inner . $this->options->newline
                . str_repeat($this->options->indent, $depth) . ')';
        }
        if ($source instanceof FileQueryNode || $source instanceof CteReferenceNode) {
            return $this->printer->print($source);
        }
        return $source !== null ? $this->printer->print($source) : '';
    }

    /**
     * @param CommonTableExpressionNode[] $ctes
     */
    private function renderWithClause(array $ctes, int $depth, ?Comments $comments = null): string
    {
        $ind = str_repeat($this->options->indent, $depth);

        $parts = [];
        foreach ($ctes as $cte) {
            // Body indented one level deeper; the closing `)` aligns back with
            // the CTE header (depth level), matching how `renderSource()` renders
            // nested subqueries. Sibling CTEs join on a single line via `, ` so
            // the comma sits right after the previous `)` (`), next AS (`).
            $body = $this->statement($cte->query, $depth + 1, $comments, false);
            $parts[] = self::quoteAliasIfNeeded($cte->name) . ' ' . $this->kw('AS') . ' ('
                . $this->options->newline . $body
                . $this->options->newline . $ind . ')';
        }

        return $ind . $this->kw('WITH') . ' ' . implode(', ', $parts);
    }

    private function renderJoin(JoinClauseNode $join, int $depth, ?Comments $comments = null): string
    {
        $type = match ($join->type) {
            JoinType::INNER => 'INNER JOIN',
            JoinType::LEFT => 'LEFT JOIN',
            JoinType::RIGHT => 'RIGHT JOIN',
            JoinType::FULL => 'FULL JOIN',
        };
        $source = $this->renderSource($join->source, $depth, $comments);
        $on = $this->printer->print($join->on);
        return $this->kw($type) . ' ' . $source
            . ' ' . $this->kw('AS') . ' ' . self::quoteAliasIfNeeded($join->alias)
            . ' ' . $this->kw('ON') . ' ' . $on;
    }

    private function kw(string $text): string
    {
        return $this->options->uppercaseKeywords ? strtoupper($text) : strtolower($text);
    }
}
