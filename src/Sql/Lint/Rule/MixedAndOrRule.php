<?php

namespace FQL\Sql\Lint\Rule;

use FQL\Enum\LogicalOperator;
use FQL\Sql\Ast\Expression\ConditionGroupNode;
use FQL\Sql\Lint\AstWalker;
use FQL\Sql\Lint\LintContext;
use FQL\Sql\Lint\LintIssue;
use FQL\Sql\Lint\Rule;
use FQL\Sql\Lint\Severity;
use FQL\Sql\Token\Span;

/**
 * Warns where FQL and SQL read the same conditions differently. FQL joins the
 * conditions of one group from left to right, so `a OR b AND c` means
 * `(a OR b) AND c`; SQL binds AND tighter (then XOR, then OR) and reads it as
 * `a OR (b AND c)`. The two agree while every operator binds at most as tightly as
 * the ones before it (`a AND b OR c`), so only a tighter operator after a looser one
 * in the same group is reported. Parentheses settle it either way.
 *
 * Span: the conditions of the group, from the first to the last. Params:
 * `['operator' => 'AND', 'after' => 'OR']` – the tighter operator and the looser
 * one written before it.
 */
final class MixedAndOrRule implements Rule
{
    public function id(): string
    {
        return 'mixed-and-or';
    }

    public function severity(): Severity
    {
        return Severity::WARNING;
    }

    public function check(LintContext $ctx): array
    {
        $issues = [];
        foreach (AstWalker::findAll($ctx->ast, ConditionGroupNode::class) as $group) {
            $loosest = null;
            foreach ($group->entries as $index => $entry) {
                if ($index === 0) {
                    continue;
                }
                $operator = $entry['logical'];
                if ($loosest !== null && self::binding($operator) > self::binding($loosest)) {
                    $issues[] = new LintIssue(
                        $this->severity(),
                        $this->id(),
                        sprintf(
                            '%s after %s is evaluated from left to right, not before %s as in SQL. '
                            . 'Add parentheses to group the conditions.',
                            $operator->value,
                            $loosest->value,
                            $loosest->value
                        ),
                        $group->position,
                        self::entriesSpan($group),
                        ['operator' => $operator->value, 'after' => $loosest->value]
                    );
                    break;
                }
                if ($loosest === null || self::binding($operator) < self::binding($loosest)) {
                    $loosest = $operator;
                }
            }
        }
        return $issues;
    }

    /** How tightly the operator binds in SQL: AND before XOR before OR. */
    private static function binding(LogicalOperator $operator): int
    {
        return match ($operator) {
            LogicalOperator::AND => 3,
            LogicalOperator::XOR => 2,
            LogicalOperator::OR => 1,
        };
    }

    /** From the first condition of the group to its last one; null when one lacks a span. */
    private static function entriesSpan(ConditionGroupNode $group): ?Span
    {
        $first = $group->entries[0]['condition']->span() ?? null;
        $last = $group->entries[count($group->entries) - 1]['condition']->span() ?? null;
        if ($first === null || $last === null) {
            return $group->span;
        }
        return new Span($first->start, $last->end);
    }
}
