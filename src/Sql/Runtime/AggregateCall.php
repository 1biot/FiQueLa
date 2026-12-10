<?php

namespace FQL\Sql\Runtime;

use FQL\Exception;
use FQL\Functions\FunctionRegistry;
use FQL\Sql\Ast\Expression\ExpressionNode;
use FQL\Sql\Ast\Expression\FunctionCallNode;
use FQL\Sql\Ast\Expression\LiteralNode;
use FQL\Sql\Ast\Expression\StarNode;
use FQL\Sql\Ast\Expression\SubQueryNode;
use FQL\Sql\Builder\ExpressionCompiler;
use FQL\Sql\Token\Position;

/**
 * An aggregate call (`COUNT(*)`, `AVG(price)`) as the grouping phase computes it.
 *
 * A SELECT field that is an aggregate is computed under its own name. An aggregate
 * inside an expression – `ROUND(AVG(price), 2)` in SELECT, `COUNT(*) > 1` in HAVING,
 * `MAX(price)` in ORDER BY – is computed in the same pass under a hidden key of the
 * group's row ({@see key()}), where {@see ExpressionEvaluator} reads it; the hidden
 * keys never reach the result. When the SELECT already has the same aggregate
 * ({@see signature()}), the hidden key gets that field's value instead of a second
 * accumulator.
 *
 * @phpstan-import-type AggregateSpec from \FQL\Traits\Select
 */
final class AggregateCall
{
    private const KEY_PREFIX = "\0aggregate:";

    /** @var \WeakMap<FunctionCallNode, string>|null */
    private static ?\WeakMap $keys = null;

    /**
     * The hidden key of the call's value in a group's row: the same text for the same
     * call wherever it is written (`count(*)` in HAVING and `COUNT(*)` in ORDER BY).
     */
    public static function key(FunctionCallNode $call): string
    {
        if (self::$keys === null) {
            /** @var \WeakMap<FunctionCallNode, string> $keys */
            $keys = new \WeakMap();
            self::$keys = $keys;
        }
        $key = self::$keys[$call] ?? null;
        if ($key === null) {
            $key = self::KEY_PREFIX . (new ExpressionCompiler())->renderExpression($call);
            self::$keys->offsetSet($call, $key);
        }
        return $key;
    }

    /**
     * What an aggregate computes for a group: specs with the same signature give the
     * same value, so one accumulator serves both (`COUNT(id) AS n` in SELECT and
     * `COUNT(id)` in HAVING). The function, its options and its argument decide:
     * `COUNT(*)` and `COUNT(id)` differ (NULLs), as do `COUNT(DISTINCT id)` and
     * `COUNT(id)`, or GROUP_CONCAT with another separator. Null for COLLECT_OBJECT,
     * whose options hold its inner SELECT.
     *
     * @param AggregateSpec $spec
     */
    public static function signature(array $spec): ?string
    {
        $options = $spec['options'];
        if (isset($options['selectItems'])) {
            return null;
        }
        ksort($options);
        return $spec['class'] . "\0" . json_encode($options, JSON_THROW_ON_ERROR) . "\0"
            . (new ExpressionCompiler())->renderExpression($spec['expression']);
    }

    /**
     * The aggregates of an expression, outermost first; neither the arguments of an
     * aggregate nor a subquery are searched (they have their own).
     *
     * @return list<FunctionCallNode>
     */
    public static function findIn(ExpressionNode $node): array
    {
        $found = [];
        self::collect($node, $found);
        return $found;
    }

    /**
     * @param list<FunctionCallNode> $found
     */
    private static function collect(mixed $value, array &$found): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::collect($item, $found);
            }
            return;
        }
        // Only AST nodes (CASE branches and condition groups included), not enums or values.
        if (!is_object($value) || !str_starts_with($value::class, 'FQL\\Sql\\Ast\\')) {
            return;
        }
        if ($value instanceof FunctionCallNode && FunctionRegistry::isAggregate($value->name)) {
            $found[] = $value;
            return;
        }
        if ($value instanceof SubQueryNode) {
            return;
        }
        foreach (get_object_vars($value) as $child) {
            self::collect($child, $found);
        }
    }

    /**
     * What the grouping phase needs to compute the call: the aggregate class, the
     * expression it accumulates and its options (DISTINCT, the GROUP_CONCAT
     * separator). COLLECT_OBJECT needs more options, which the SELECT adds.
     *
     * @return AggregateSpec
     * @throws Exception\UnexpectedValueException for a name that is not an aggregate
     * @throws Exception\InvalidArgumentException for COUNT(DISTINCT *)
     */
    public static function spec(FunctionCallNode $call): array
    {
        $name = strtoupper($call->name);
        $class = FunctionRegistry::getAggregate($name);
        if ($class === null) {
            throw new Exception\UnexpectedValueException(
                sprintf('Aggregate function "%s" is not registered', $name)
            );
        }

        $args = $call->arguments;
        $expression = $args[0] ?? new StarNode(Position::synthetic());

        // Reject nonsensical COUNT(DISTINCT *) early — the Count aggregate treats
        // the star value as identical across rows, which would always return 1.
        if ($name === 'COUNT' && $call->distinct && $expression instanceof StarNode) {
            throw new Exception\InvalidArgumentException('DISTINCT is not supported with COUNT(*)');
        }

        $options = ['distinct' => $call->distinct];
        if ($name === 'GROUP_CONCAT' && isset($args[1]) && $args[1] instanceof LiteralNode) {
            $options['separator'] = (string) $args[1]->value;
        }

        return ['class' => $class, 'expression' => $expression, 'options' => $options];
    }
}
