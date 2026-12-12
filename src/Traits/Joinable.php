<?php

namespace FQL\Traits;

use FQL\Enum;
use FQL\Exception;
use FQL\Exception\InvalidFormatException;
use FQL\Interface\Query;
use FQL\Results\JoinCondition;
use FQL\Sql;
use FQL\Sql\Ast\Expression\ColumnReferenceNode;
use FQL\Sql\Ast\Expression\ConditionExpressionNode;
use FQL\Sql\Ast\Expression\ConditionGroupNode;
use FQL\Sql\Ast\Expression\ExpressionNode;
use FQL\Sql\Ast\Expression\LiteralNode;
use FQL\Sql\Token\Position;
use FQL\Stream\ArrayStreamProvider;

/**
 * @phpstan-import-type StreamProviderArrayIterator from ArrayStreamProvider
 * @phpstan-import-type StreamProviderArrayIteratorValue from ArrayStreamProvider
 * @phpstan-type JoinAbleArray array{
 *     type: Enum\Join,
 *     table: Query,
 *     alias: string,
 *     condition: ?ConditionGroupNode
 * }
*/
trait Joinable
{
    /**
     * List of joins
     * @var JoinAbleArray[]
     */
    private array $joins = [];
    private bool $joinApplied = false;
    private bool $joinableBlocked = false;

    public function blockJoinable(): void
    {
        $this->joinableBlocked = true;
    }

    public function isJoinableEmpty(): bool
    {
        return $this->joins === [];
    }

    public function join(Query $query, string $alias = ''): Query
    {
        $this->innerJoin($query, $alias);
        return $this;
    }

    public function innerJoin(Query $query, string $alias = ''): Query
    {
        $this->addJoin($query, Enum\Join::INNER, $alias);
        return $this;
    }

    public function leftJoin(Query $query, string $alias = ''): Query
    {
        $this->addJoin($query, Enum\Join::LEFT, $alias);
        return $this;
    }

    public function rightJoin(Query $query, string $alias = ''): Query
    {
        $this->addJoin($query, Enum\Join::RIGHT, $alias);
        return $this;
    }

    public function fullJoin(Query $query, string $alias = ''): Query
    {
        $this->addJoin($query, Enum\Join::FULL, $alias);
        return $this;
    }

    /**
     * Adds a condition to the ON of the last join. Several calls are joined by AND.
     *
     * - `on('p.id', Operator::EQUAL, 'pr.productId')` compares two columns (or
     *   expressions), in either order;
     * - `on('p.id = pr.productId AND pr.currency = "CZK"')` takes a whole condition
     *   written as in WHERE: any operator, AND/OR/XOR, parentheses, expressions;
     * - a parsed condition group (used by the SQL builder), alone.
     *
     * @throws Exception\JoinException without a join, or with arguments of neither form
     */
    public function on(
        string|ConditionGroupNode $leftKey,
        ?Enum\Operator $operator = null,
        ?string $rightKey = null
    ): Query {
        $joinKey = array_key_last($this->joins);
        if ($joinKey === null) {
            throw new Exception\JoinException('Cannot use "ON" condition without a join');
        }

        $whole = $operator === null && $rightKey === null;
        if ($leftKey instanceof ConditionGroupNode && $whole) {
            $group = $leftKey;
        } elseif (is_string($leftKey) && $whole) {
            $group = Sql\Provider::parseCondition($leftKey);
        } elseif (is_string($leftKey) && $operator !== null && $rightKey !== null) {
            $group = new ConditionGroupNode([[
                'logical' => Enum\LogicalOperator::AND,
                'condition' => new ConditionExpressionNode(
                    $this->joinOperand($leftKey),
                    $operator,
                    $this->joinOperand($rightKey),
                    Position::synthetic()
                ),
            ]], Position::synthetic());
        } else {
            throw new Exception\JoinException(
                'ON takes either a whole condition, or a left key, an operator and a right key'
            );
        }

        if ($group->entries === []) {
            throw new Exception\JoinException('ON condition cannot be empty');
        }

        $existing = $this->joins[$joinKey]['condition'];
        if ($existing === null) {
            $this->joins[$joinKey]['condition'] = $group;
        } else {
            // A group of several conditions keeps them together: `a AND (b OR c)`.
            $this->joins[$joinKey]['condition'] = $existing->withAppended(
                Enum\LogicalOperator::AND,
                count($group->entries) === 1 ? $group->entries[0]['condition'] : $group
            );
        }

        return $this;
    }

    /**
     * A key of the three-argument on(): a column path (`id`, `pr.productId`,
     * `` `my key` ``) is a column, as on() has always read it, even where FQL would
     * read a number; any other expression (`LOWER(code)`, `price * 2`) is evaluated.
     */
    private function joinOperand(string $key): ExpressionNode
    {
        try {
            $node = Sql\Provider::parseExpression($key);
        } catch (Sql\Parser\ParseException) {
            $node = null;
        }

        if ($node === null || $node instanceof ColumnReferenceNode || $node instanceof LiteralNode) {
            return new ColumnReferenceNode($key, Position::synthetic());
        }

        return $node;
    }

    private function asJoin(string $alias): void
    {
        if ($alias === '') {
            throw new Exception\AliasException('JOIN alias cannot be empty');
        }

        $joinKey = array_key_last($this->joins);
        if ($joinKey === null) {
            throw new Exception\AliasException('Cannot use alias without a join');
        }

        $this->joins[$joinKey]['alias'] = $alias;
    }

    private function addJoin(Query $query, Enum\Join $type, string $alias): void
    {
        if ($this->joinableBlocked) {
            throw new Exception\QueryLogicException('JOIN is not allowed in DESCRIBE mode');
        }

        $this->joins[] = [
            'type' => $type,
            'table' => $query,
            'alias' => $alias,
            'condition' => null,
        ];
    }

    /**
     * Generates a SQL-like string for all defined joins.
     * @return string The SQL-like representation of joins.
     * @throws InvalidFormatException
     */
    private function joinsToString(): string
    {
        $joinStrings = [];
        foreach ($this->joins as $join) {
            /** @var Query $table */
            $table = $join['table'];
            if ($join['alias'] === '') {
                throw new Exception\JoinException(
                    'Join alias is required. Use ->as(\'alias\') or pass alias as second parameter to join()'
                );
            }

            if ($table->isSimpleQuery()) {
                $tableString = PHP_EOL . "\t" . $table->provideFileQuery(true);
            } else {
                $tableString = PHP_EOL . sprintf(
                    '(' . PHP_EOL . "\t%s" . PHP_EOL . ')',
                    str_replace(PHP_EOL, PHP_EOL . "\t", (string) $table)
                );
            }

            $alias = ' AS ' . $join['alias'];
            $condition = JoinCondition::render($join['condition']);

            $joinStrings[] = PHP_EOL . sprintf(
                '%s %s%s ON %s',
                strtoupper($join['type']->value),
                $tableString,
                $alias,
                $condition
            );
        }

        // Each entry already begins with `PHP_EOL` — join with an empty
        // string so consecutive JOINs render adjacent (`INNER JOIN …\nLEFT
        // JOIN …`) instead of producing a stray blank line between them.
        return implode('', $joinStrings);
    }
}
