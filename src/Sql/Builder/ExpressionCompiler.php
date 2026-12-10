<?php

namespace FQL\Sql\Builder;

use FQL\Enum;
use FQL\Exception;
use FQL\Sql\Ast\Expression\BinaryOpNode;
use FQL\Sql\Ast\Expression\CastExpressionNode;
use FQL\Sql\Ast\Expression\CollectObjectExpressionNode;
use FQL\Sql\Ast\Expression\ColumnReferenceNode;
use FQL\Sql\Ast\Expression\ConditionExpressionNode;
use FQL\Sql\Ast\Expression\ConditionGroupNode;
use FQL\Sql\Ast\Expression\ExpressionNode;
use FQL\Sql\Ast\Expression\FunctionCallNode;
use FQL\Sql\Ast\Expression\LiteralNode;
use FQL\Sql\Ast\Expression\MatchAgainstNode;
use FQL\Sql\Ast\Expression\ParenthesizedNode;
use FQL\Sql\Ast\Expression\StarNode;
use FQL\Sql\Ast\Expression\UnaryMinusNode;
use FQL\Sql\Printer\FqlPrinter;
use FQL\Sql\Printer\UnprintableNodeException;

/**
 * Converts AST ExpressionNode / ConditionGroupNode trees back into FQL string form.
 *
 * Used by the query builder for:
 *  - `whenCase($conditionString, $thenStatement)` — the existing `Interface\Query` API
 *    accepts pre-rendered strings, so CASE branches must be serialised back to SQL.
 *  - `SimpleCondition::value` storage — scalar extraction from an ExpressionNode, so
 *    condition evaluation at runtime has the same shape as the legacy parser produced.
 */
final class ExpressionCompiler
{
    /**
     * Serialises an expression into FQL-string form (the form accepted by the legacy
     * `whenCase`/`if`/`case` APIs that take strings).
     */
    public function renderExpression(ExpressionNode $node): string
    {
        if ($node instanceof LiteralNode) {
            return $this->renderLiteral($node);
        }
        if ($node instanceof ColumnReferenceNode) {
            return $this->renderColumn($node);
        }
        if ($node instanceof StarNode) {
            return '*';
        }
        if ($node instanceof FunctionCallNode) {
            $prefix = $node->distinct ? 'DISTINCT ' : '';
            $args = array_map(fn (ExpressionNode $a): string => $this->renderExpression($a), $node->arguments);
            return $node->name . '(' . $prefix . implode(', ', $args) . ')';
        }
        if ($node instanceof CastExpressionNode) {
            return 'CAST(' . $this->renderExpression($node->value) . ' AS ' . strtoupper($node->targetType->value) . ')';
        }
        if ($node instanceof MatchAgainstNode) {
            $fields = implode(', ', array_map(
                fn (ColumnReferenceNode $f): string => $this->renderColumn($f),
                $node->fields
            ));
            return sprintf(
                'MATCH(%s) AGAINST("%s IN %s MODE")',
                $fields,
                $node->searchQuery,
                $node->mode->value
            );
        }
        if ($node instanceof ParenthesizedNode) {
            // Arithmetic is written as function calls here, so no parentheses are needed.
            return $this->renderExpression($node->expression);
        }
        if ($node instanceof UnaryMinusNode) {
            $operand = $this->renderExpression($node->operand);
            // `--` would start a comment.
            return (str_starts_with($operand, '-') ? '- ' : '-') . $operand;
        }
        if ($node instanceof BinaryOpNode) {
            return sprintf(
                '%s(%s, %s)',
                $node->operator->functionName(),
                $this->renderExpression($node->left),
                $this->renderExpression($node->right)
            );
        }
        if ($node instanceof \FQL\Sql\Ast\Expression\CaseExpressionNode) {
            $parts = ['CASE'];
            foreach ($node->branches as $branch) {
                $parts[] = sprintf(
                    'WHEN %s THEN %s',
                    $this->renderConditionGroup($branch->condition),
                    $this->renderExpression($branch->then)
                );
            }
            if ($node->else !== null) {
                $parts[] = 'ELSE ' . $this->renderExpression($node->else);
            }
            $parts[] = 'END';
            return implode(' ', $parts);
        }
        if ($node instanceof \FQL\Sql\Ast\Expression\ConditionGroupNode) {
            return $this->renderConditionGroup($node);
        }
        if ($node instanceof \FQL\Sql\Ast\Expression\ConditionExpressionNode) {
            return $this->renderCondition($node);
        }
        if ($node instanceof CollectObjectExpressionNode) {
            $parts = [];
            foreach ($node->selectItems as $item) {
                $rendered = $this->renderExpression($item['expression']);
                if ($item['alias'] !== null) {
                    $rendered .= ' AS ' . $this->renderAlias($item['alias']);
                }
                $parts[] = $rendered;
            }
            $body = implode(', ', $parts);
            if ($node->orderings !== []) {
                $orderRendered = [];
                foreach ($node->orderings as $ord) {
                    $orderRendered[] = $this->renderExpression($ord->expression)
                        . ' ' . strtoupper($ord->direction->value);
                }
                $body .= ' ORDER BY ' . implode(', ', $orderRendered);
            }
            return $body;
        }
        throw new Exception\QueryLogicException(
            sprintf('Cannot render expression of type %s', get_class($node))
        );
    }

    /**
     * A column as FQL that parses back to the same column. The tokenizer strips the
     * backticks from a single quoted segment (`` `variant:Size` `` → `variant:Size`), so
     * the bare name would not re-parse inside a function call, and the fluent API would
     * then read the whole call as one unknown column. Names that FQL cannot write are
     * returned as they are, which is what this method did before.
     */
    private function renderColumn(ColumnReferenceNode $node): string
    {
        try {
            return FqlPrinter::columnReference($node->name);
        } catch (UnprintableNodeException) {
            return $node->name;
        }
    }

    private function renderAlias(string $alias): string
    {
        try {
            return FqlPrinter::identifier($alias);
        } catch (UnprintableNodeException) {
            return $alias;
        }
    }

    /**
     * Serialises a LiteralNode back to its FQL textual form (numbers unchanged, strings
     * wrapped in double quotes, or single quotes when they contain a double quote,
     * booleans/null keyword-cased).
     */
    public function renderLiteral(LiteralNode $node): string
    {
        if ($node->value === null) {
            return 'NULL';
        }
        if (is_bool($node->value)) {
            return $node->value ? 'TRUE' : 'FALSE';
        }
        if (is_string($node->value)) {
            try {
                return FqlPrinter::stringLiteral($node->value);
            } catch (UnprintableNodeException) {
                // Contains both quote characters; FQL strings have no escapes.
                return '"' . $node->value . '"';
            }
        }
        return (string) $node->value;
    }

    /**
     * Renders a ConditionGroupNode into the FQL WHERE-style form (e.g. `a = 1 AND b > 2`)
     * used by whenCase() and similar legacy APIs.
     */
    public function renderConditionGroup(ConditionGroupNode $group): string
    {
        $out = '';
        foreach ($group->entries as $index => $entry) {
            if ($index > 0) {
                $out .= $entry['logical']->render(true);
            }
            $condition = $entry['condition'];
            if ($condition instanceof ConditionGroupNode) {
                $out .= '(' . $this->renderConditionGroup($condition) . ')';
            } else {
                $out .= $this->renderCondition($condition);
            }
        }
        return $out;
    }

    public function renderCondition(ConditionExpressionNode $condition): string
    {
        $field = $this->renderExpression($condition->left);
        $right = $this->renderRightForOperator($condition->right, $condition->operator);
        return $condition->operator->render($field, $right);
    }

    /**
     * @param ExpressionNode|Enum\Type|ExpressionNode[] $right
     * @return array<int, mixed>|float|int|string|Enum\Type
     */
    public function scalarRightValue(
        ExpressionNode|Enum\Type|array $right,
        Enum\Operator $operator
    ): array|float|int|string|Enum\Type {
        if ($right instanceof Enum\Type) {
            return $right;
        }
        if (is_array($right)) {
            // IN / BETWEEN — scalar list
            return array_map(fn (ExpressionNode $n): float|int|string => $this->scalarOf($n), $right);
        }
        return $this->scalarOf($right);
    }

    /**
     * @return int|float|string
     */
    private function scalarOf(ExpressionNode $node): int|float|string
    {
        if ($node instanceof LiteralNode) {
            $value = $node->value;
            if (is_int($value) || is_float($value) || is_string($value)) {
                return $value;
            }
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }
            return '';
        }
        if ($node instanceof ColumnReferenceNode) {
            return $node->name;
        }
        if ($node instanceof StarNode) {
            return '*';
        }
        return $this->renderExpression($node);
    }

    /**
     * Prepares the right-hand side value in the shape expected by `Operator::render()`.
     *
     * @param ExpressionNode|Enum\Type|ExpressionNode[] $right
     * @return array<int, string|int|float>|float|int|string|Enum\Type
     */
    private function renderRightForOperator(
        ExpressionNode|Enum\Type|array $right,
        Enum\Operator $operator
    ): array|float|int|string|Enum\Type {
        if ($right instanceof Enum\Type) {
            return $right;
        }
        if (is_array($right)) {
            return array_map(fn (ExpressionNode $n): int|float|string => $this->scalarOf($n), $right);
        }
        return $this->scalarOf($right);
    }
}
