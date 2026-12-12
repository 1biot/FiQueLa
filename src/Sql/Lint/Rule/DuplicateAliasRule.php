<?php

namespace FQL\Sql\Lint\Rule;

use FQL\Sql\Ast\HasSpan;
use FQL\Sql\Ast\Node\JoinClauseNode;
use FQL\Sql\Ast\Node\SelectFieldNode;
use FQL\Sql\Lint\LintContext;
use FQL\Sql\Lint\LintIssue;
use FQL\Sql\Lint\Rule;
use FQL\Sql\Lint\Severity;
use FQL\Sql\Token\Span;

/**
 * Reports duplicate explicit aliases inside a single SELECT list
 * (e.g. `SELECT a AS x, b AS x`). The fluent / runtime path would silently
 * overwrite the second occurrence in the `selectedFields` map keyed by
 * alias, producing a single column in the output — nearly always a bug.
 *
 * Also reports a JOIN alias already used by FROM or by another JOIN
 * (`FROM a AS p JOIN b AS p`): the query fails on it when it runs.
 *
 * Span: the repeated alias (position stays the start of its field). Params:
 * `['alias' => …]`.
 */
final class DuplicateAliasRule implements Rule
{
    public function id(): string
    {
        return 'duplicate-alias';
    }

    public function severity(): Severity
    {
        return Severity::ERROR;
    }

    public function check(LintContext $ctx): array
    {
        $issues = [];
        $seen = [];   // alias => SelectFieldNode
        foreach ($ctx->ast->fields as $field) {
            if (!$field instanceof SelectFieldNode) {
                continue;
            }
            if ($field->alias === null || $field->excluded) {
                continue;
            }
            $alias = $field->alias;
            if (isset($seen[$alias])) {
                $issues[] = new LintIssue(
                    $this->severity(),
                    $this->id(),
                    sprintf('Alias "%s" is defined more than once in SELECT.', $alias),
                    $field->position,
                    self::aliasSpan($field, $alias, $ctx->source),
                    ['alias' => $alias]
                );
            } else {
                $seen[$alias] = $field;
            }
        }

        $sources = $ctx->ast->from?->alias !== null ? [$ctx->ast->from->alias => 'FROM'] : [];
        foreach ($ctx->ast->joins as $join) {
            if (isset($sources[$join->alias])) {
                $issues[] = new LintIssue(
                    $this->severity(),
                    $this->id(),
                    sprintf(
                        'Alias "%s" is used by %s; every source needs an alias of its own.',
                        $join->alias,
                        $sources[$join->alias] === 'FROM' ? 'FROM and by a JOIN' : 'two JOINs'
                    ),
                    $join->position,
                    self::joinAliasSpan($join, $ctx->source),
                    ['alias' => $join->alias]
                );
            } else {
                $sources[$join->alias] = 'JOIN';
            }
        }

        return $issues;
    }

    /**
     * Span of the alias of a JOIN (`p` or `` `p` `` after AS, before ON). Falls back to
     * the whole JOIN.
     */
    private static function joinAliasSpan(JoinClauseNode $join, string $sql): ?Span
    {
        $source = $join->source instanceof HasSpan ? $join->source->span() : null;
        $on = $join->on->span;
        if ($source === null || $on === null || $on->start < $source->end) {
            return $join->span;
        }
        $between = substr($sql, $source->end, $on->start - $source->end);
        $pattern = '/\bAS\s+(`' . preg_quote($join->alias, '/') . '`|' . preg_quote($join->alias, '/') . ')(?![\w`])/i';
        if (preg_match($pattern, $between, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return $join->span;
        }
        $start = $source->end + $matches[1][1];
        return new Span($start, $start + strlen($matches[1][0]));
    }

    /**
     * Span of the alias itself (`x` or `` `x` `` in `b AS x`): the field ends with it.
     * Falls back to the whole field.
     */
    private static function aliasSpan(SelectFieldNode $field, string $alias, string $sql): ?Span
    {
        $span = $field->span;
        if ($span === null) {
            return null;
        }
        $text = $span->slice($sql);
        foreach (['`' . $alias . '`', $alias] as $written) {
            if (strlen($written) < strlen($text) && str_ends_with($text, $written)) {
                return new Span($span->end - strlen($written), $span->end);
            }
        }
        return $span;
    }
}
