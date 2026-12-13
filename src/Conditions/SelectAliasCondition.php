<?php

namespace FQL\Conditions;

use FQL\Exception\QueryLogicException;

/**
 * A fluent WHERE condition whose field is a SELECT alias (`where('b', …)` after
 * `SELECT LOWER(brand) AS b`). WHERE runs before SELECT, so the alias has no value
 * there, as in SQL: the condition reads the field of the row with that name, and throws
 * for a row without such a field instead of reading null (which silently matched
 * nothing). A field of the row wins even when its value is null, so a condition that
 * reads a source column by its name keeps reading it.
 *
 * Reading the field is the first thing {@see SimpleCondition::evaluate()} does, so the
 * check runs when the field is read. A condition written as an expression is checked
 * by its evaluator instead ({@see ExpressionCondition::withMissingFieldErrors()}), when
 * the expression reads the column.
 *
 * Built by {@see \FQL\Results\Stream}; the query keeps the condition as written.
 *
 * @internal
 */
final class SelectAliasCondition extends Condition
{
    /**
     * @param string $key the key of the row the field reads (`b` for `` `b` ``)
     * @param string $message the message of the error for a row without that key
     */
    public function __construct(
        private readonly SimpleCondition $condition,
        private readonly string $key,
        private readonly string $message
    ) {
        parent::__construct($condition->logicalOperator);
    }

    /**
     * @throws QueryLogicException for a row without a field named as the alias
     */
    public function evaluate(array $item, bool $nestingValues): bool
    {
        if (!array_key_exists($this->key, $item)) {
            throw new QueryLogicException($this->message);
        }
        return $this->condition->evaluate($item, $nestingValues);
    }

    public function render(): string
    {
        return $this->condition->render();
    }
}
