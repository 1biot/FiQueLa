<?php

namespace FQL\Conditions;

use FQL\Exception\QueryLogicException;

/**
 * A WHERE condition that names a SELECT alias. WHERE runs before SELECT, so the alias
 * has no value there, as in SQL: the condition reads the field of the row with that
 * name, and throws for a row without such a field instead of reading null (which
 * silently matched nothing). A field of the row wins even when its value is null, so a
 * condition that reads a source column by its name keeps reading it.
 *
 * Built by {@see \FQL\Results\Stream} for the conditions that name an alias; the query
 * keeps the condition as written.
 *
 * @internal
 */
final class SelectAliasCondition extends Condition
{
    /**
     * @param array<string, string> $aliases the aliases the condition names => the
     *        message of the error for a row without a field of that name
     */
    public function __construct(
        private readonly Condition $condition,
        private readonly array $aliases
    ) {
        parent::__construct($condition->logicalOperator);
    }

    /**
     * @throws QueryLogicException for a row without a field named as the alias
     */
    public function evaluate(array $item, bool $nestingValues): bool
    {
        foreach ($this->aliases as $name => $message) {
            if (!array_key_exists($name, $item)) {
                throw new QueryLogicException($message);
            }
        }
        return $this->condition->evaluate($item, $nestingValues);
    }

    public function render(): string
    {
        return $this->condition->render();
    }
}
