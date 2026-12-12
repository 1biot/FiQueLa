<?php

namespace FQL\Results;

use FQL\Enum;
use FQL\Sql\Ast\Expression\ColumnReferenceNode;
use FQL\Sql\Ast\Expression\ConditionExpressionNode;
use FQL\Sql\Ast\Expression\ConditionGroupNode;
use FQL\Sql\Ast\Expression\ExpressionNode;
use FQL\Sql\Ast\Expression\SubQueryNode;
use FQL\Sql\Printer\FqlPrinter;
use FQL\Sql\Printer\UnprintableNodeException;
use FQL\Sql\Builder\ExpressionCompiler;
use FQL\Sql\Runtime\ExpressionEvaluator;
use FQL\Traits\Helpers\EnhancedNestedArrayAccessor;

/**
 * The ON condition of one JOIN, split for the hash join.
 *
 * Every top-level `AND` part that compares an expression of the joined table with an
 * expression of the tables before it by `=` or `==` (`p.id = pr.productId` as well as
 * `pr.productId = p.id`) becomes a key: the right rows are stored in a hashmap under
 * their key values and every left row looks up only the rows with the same values.
 * The rest of the condition (other operators, OR, conditions on one table only) is
 * evaluated for every such pair. Without any key every left row is compared with
 * every right row.
 *
 * Which table a column belongs to is decided by its first segment: the JOIN alias
 * means the joined table, the FROM alias or the alias of an earlier JOIN the tables
 * before it. A column without such a prefix is a column of the tables before it,
 * unless the other side of `=` already belongs there: then it is a column of the
 * joined table (`ON u.id = user_id`). When neither side has a prefix, the left one
 * belongs to the tables before the join and the right one to the joined table
 * (`ON id = user_id`), as JOIN has always read it. Outside a key, such a column is
 * looked up in the tables before the join first and in the joined table after that.
 *
 * A key value NULL (or an empty string) never matches, as in SQL.
 */
final class JoinCondition
{
    use EnhancedNestedArrayAccessor;

    private const SIDE_LEFT = 'left';
    private const SIDE_RIGHT = 'right';
    private const SIDE_UNKNOWN = 'unknown';
    private const SIDE_CONSTANT = 'constant';
    private const SIDE_MIXED = 'mixed';

    /** The first segment of a column path: a backticked key or a plain one. */
    private const FIRST_SEGMENT = '/^\s*(?:`([^`]+)`|([^.`\[\]]+))/';

    /** @var list<array{left: ExpressionNode, right: ExpressionNode, operator: Enum\Operator}> */
    private array $keys = [];

    /**
     * Per key, the path a plain column of the key reads directly from the row, without
     * the evaluator: the left one in the left row, the right one in the right row
     * (without the JOIN alias). Null for any other expression.
     *
     * @var list<array{left: ?string, right: ?string}>
     */
    private array $keyPaths = [];

    private ?ConditionGroupNode $residual = null;

    /**
     * @param string[] $leftAliases the FROM alias and the aliases of the earlier JOINs
     */
    public function __construct(
        ConditionGroupNode $condition,
        private readonly string $alias,
        private readonly array $leftAliases,
        private readonly ExpressionEvaluator $evaluator = new ExpressionEvaluator()
    ) {
        $residual = [];
        foreach (self::conjuncts($condition) as $part) {
            $key = $part instanceof ConditionExpressionNode ? $this->key($part) : null;
            if ($key !== null) {
                $this->keys[] = $key;
                $this->keyPaths[] = [
                    'left' => self::directPath($key['left'], null),
                    'right' => self::directPath($key['right'], $this->alias),
                ];
            } else {
                $residual[] = ['logical' => Enum\LogicalOperator::AND, 'condition' => $part];
            }
        }

        if ($residual !== []) {
            $this->residual = new ConditionGroupNode($residual, $condition->position);
        }
    }

    /**
     * True when the right rows can be looked up by key; false when every left row has
     * to be compared with every right row.
     */
    public function hasKeys(): bool
    {
        return $this->keys !== [];
    }

    /**
     * True when rows with the same hash key always satisfy the key comparisons, so
     * {@see keysMatch()} can be skipped: every key compares by `=`, which coerces its
     * values just as {@see hashKey()} does. A `==` key also compares the types.
     */
    public function hashKeyDecides(): bool
    {
        foreach ($this->keys as $key) {
            if ($key['operator'] !== Enum\Operator::EQUAL) {
                return false;
            }
        }
        return true;
    }

    /**
     * The key values of a row of the tables before the join.
     *
     * @param array<int|string, mixed> $leftRow
     * @return list<mixed>
     */
    public function leftValues(array $leftRow): array
    {
        $values = [];
        foreach ($this->keys as $index => $key) {
            $path = $this->keyPaths[$index]['left'];
            $values[] = $path !== null
                ? $this->accessNestedValue($leftRow, $path, false)
                : $this->evaluator->evaluate($key['left'], $leftRow);
        }
        return $values;
    }

    /**
     * The key values of a row of the joined table.
     *
     * @param array<int|string, mixed> $rightRow
     * @return list<mixed>
     */
    public function rightValues(array $rightRow): array
    {
        if ($this->keys === []) {
            return [];
        }

        $item = null;
        $values = [];
        foreach ($this->keys as $index => $key) {
            $path = $this->keyPaths[$index]['right'];
            if ($path !== null) {
                $values[] = $path === '' ? $rightRow : $this->accessNestedValue($rightRow, $path, false);
                continue;
            }
            $item ??= [$this->alias => $rightRow];
            $values[] = $this->evaluator->evaluate($key['right'], $item, $rightRow);
        }
        return $values;
    }

    /**
     * The hashmap key of the key values; null when one of them cannot match anything
     * (NULL, an empty string, an object). Values that `=` finds equal share a key, and
     * values with the same key are equal by `=`.
     *
     * @param list<mixed> $values
     */
    public static function hashKey(array $values): ?string
    {
        if (count($values) === 1) {
            return self::hashPart($values[0]);
        }

        $key = '';
        foreach ($values as $value) {
            $part = self::hashPart($value);
            if ($part === null) {
                return null;
            }
            // The length keeps the parts apart whatever characters a string holds.
            $key .= strlen($part) . '|' . $part;
        }
        return $key;
    }

    /**
     * Whether the key values of a left and a right row satisfy the key comparisons
     * (`=` coerces as in WHERE, `==` compares types as well). Needed for rows with the
     * same hash key only when {@see hashKeyDecides()} is false.
     *
     * @param list<mixed> $leftValues
     * @param list<mixed> $rightValues
     */
    public function keysMatch(array $leftValues, array $rightValues): bool
    {
        foreach ($this->keys as $index => $key) {
            if (!$key['operator']->evaluate($leftValues[$index], $rightValues[$index])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the rest of the condition holds for a joined row. A column without a
     * prefix is looked up in the joined row first and in the right row after that.
     *
     * @param array<int|string, mixed> $joinedRow
     * @param array<int|string, mixed> $rightRow
     */
    public function residualMatches(array $joinedRow, array $rightRow): bool
    {
        return $this->residual === null
            || $this->evaluator->evaluateGroup($this->residual, $joinedRow, $rightRow);
    }

    /**
     * The condition as FQL, for EXPLAIN and the query string.
     */
    public static function render(?ConditionGroupNode $condition): string
    {
        if ($condition === null) {
            return '[No Condition]';
        }

        try {
            return (new FqlPrinter())->print($condition);
        } catch (UnprintableNodeException) {
            return (new ExpressionCompiler())->renderConditionGroup($condition);
        }
    }

    /**
     * The parts joined by AND at the top level; the whole condition when it uses OR or
     * XOR there (FQL reads `a AND b OR c` as `(a AND b) OR c`).
     *
     * @return list<ConditionExpressionNode|ConditionGroupNode>
     */
    private static function conjuncts(ConditionGroupNode $condition): array
    {
        $parts = [];
        foreach ($condition->entries as $index => $entry) {
            if ($index > 0 && $entry['logical'] !== Enum\LogicalOperator::AND) {
                return [$condition];
            }
            $parts[] = $entry['condition'];
        }
        return $parts;
    }

    /**
     * The comparison as a key – the expression of the tables before the join, the
     * one of the joined table and the operator – or null when it is not one.
     *
     * @return array{left: ExpressionNode, right: ExpressionNode, operator: Enum\Operator}|null
     */
    private function key(ConditionExpressionNode $condition): ?array
    {
        $operator = $condition->operator;
        if (
            ($operator !== Enum\Operator::EQUAL && $operator !== Enum\Operator::EQUAL_STRICT)
            || !$condition->right instanceof ExpressionNode
        ) {
            return null;
        }

        $first = $condition->left;
        $second = $condition->right;
        $firstSide = $this->side($first);
        $secondSide = $this->side($second);

        $leftOrUnknown = [self::SIDE_LEFT, self::SIDE_UNKNOWN, self::SIDE_CONSTANT];
        [$left, $right] = match (true) {
            $secondSide === self::SIDE_RIGHT && in_array($firstSide, $leftOrUnknown, true) => [$first, $second],
            $firstSide === self::SIDE_RIGHT && in_array($secondSide, $leftOrUnknown, true) => [$second, $first],
            $firstSide === self::SIDE_LEFT && $secondSide === self::SIDE_UNKNOWN => [$first, $second],
            $firstSide === self::SIDE_UNKNOWN && $secondSide === self::SIDE_LEFT => [$second, $first],
            $firstSide === self::SIDE_UNKNOWN && $secondSide === self::SIDE_UNKNOWN => [$first, $second],
            default => [null, null],
        };

        if ($left === null || $right === null) {
            return null;
        }

        // `=` and `==` are symmetric, so the operands can swap sides as they are.
        return ['left' => $left, 'right' => $right, 'operator' => $operator];
    }

    /**
     * Which table the columns of an expression belong to.
     */
    private function side(ExpressionNode $expression): string
    {
        $sides = [];
        foreach (self::columns($expression) as $column) {
            $segment = self::firstSegment($column->name);
            $sides[match (true) {
                $segment === $this->alias => self::SIDE_RIGHT,
                in_array($segment, $this->leftAliases, true) => self::SIDE_LEFT,
                default => self::SIDE_UNKNOWN,
            }] = true;
        }

        return match (true) {
            $sides === [] => self::SIDE_CONSTANT,
            isset($sides[self::SIDE_RIGHT]) => count($sides) === 1 ? self::SIDE_RIGHT : self::SIDE_MIXED,
            isset($sides[self::SIDE_LEFT]) => self::SIDE_LEFT,
            default => self::SIDE_UNKNOWN,
        };
    }

    /**
     * The column references of an expression, without those of a subquery inside it.
     *
     * @return \Generator<int, ColumnReferenceNode>
     */
    private static function columns(object $node): \Generator
    {
        if ($node instanceof ColumnReferenceNode) {
            yield $node;
            return;
        }
        if ($node instanceof SubQueryNode) {
            return;
        }
        foreach (get_object_vars($node) as $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                if (is_object($item) && str_starts_with($item::class, 'FQL\\Sql\\Ast\\')) {
                    yield from self::columns($item);
                }
            }
        }
    }

    /**
     * The path a plain column reads from its row directly: the column's path, without
     * the first segment when that is `$alias` (`pr.price` reads `price` of the right
     * row, `pr` the whole row, given as ''). Null for any other expression, and for a
     * column the evaluator reads differently (a quoted string, iteration right after
     * the alias).
     */
    private static function directPath(ExpressionNode $expression, ?string $alias): ?string
    {
        if (!$expression instanceof ColumnReferenceNode || self::isQuotedName($expression->name)) {
            return null;
        }

        $path = $expression->name;
        if ($alias === null || self::firstSegment($path) !== $alias) {
            return $path;
        }

        $first = self::firstSegmentLength($path);
        $rest = substr($path, $first);
        if ($rest === '') {
            return '';
        }
        return $rest[0] === '.' ? substr($rest, 1) : null;
    }

    private static function isQuotedName(string $name): bool
    {
        return preg_match('/^([\'"]).*\1$/s', $name) === 1;
    }

    /**
     * The first segment of a column path, without backticks: `pr` of `pr.price` and of
     * `` `pr`.price ``, but `pr.price` of `` `pr.price` `` (one key with a dot).
     */
    private static function firstSegment(string $path): string
    {
        if (preg_match(self::FIRST_SEGMENT, $path, $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
            return $path;
        }
        return $matches[1] ?? trim((string) $matches[2]);
    }

    /** Length of the first segment of a column path as written, backticks included. */
    private static function firstSegmentLength(string $path): int
    {
        return preg_match(self::FIRST_SEGMENT, $path, $matches) === 1 ? strlen($matches[0]) : strlen($path);
    }

    /**
     * One key value for the hashmap, coerced as `=` coerces it: a numeric string is
     * its number, so `"1"`, `1` and `1.0` share a key.
     */
    private static function hashPart(mixed $value): ?string
    {
        if (is_string($value)) {
            if ($value === '') {
                return null;
            }
            if (ctype_digit($value) && ($value === '0' || $value[0] !== '0') && strlen($value) < 19) {
                return 'n:' . $value;
            }
            $value = Enum\Type::matchByString($value);
        }

        return match (true) {
            $value === null => null,
            is_int($value) => 'n:' . $value,
            is_float($value) => self::floatPart($value),
            is_bool($value) => 'b:' . (int) $value,
            is_string($value) => 's:' . $value,
            is_array($value) => 'a:' . serialize($value),
            default => null,
        };
    }

    private static function floatPart(float $value): ?string
    {
        if (is_nan($value)) {
            return null;
        }
        if ($value == floor($value) && abs($value) < 9.0E18) {
            return 'n:' . (int) $value;
        }
        return 'n:' . sprintf('%.17G', $value);
    }
}
