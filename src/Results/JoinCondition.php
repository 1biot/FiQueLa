<?php

namespace FQL\Results;

use FQL\Enum;
use FQL\Sql\Ast\Expression\ColumnReferenceNode;
use FQL\Sql\Ast\Expression\ConditionExpressionNode;
use FQL\Sql\Ast\Expression\ConditionGroupNode;
use FQL\Sql\Ast\Expression\ExpressionNode;
use FQL\Sql\Ast\Expression\SubQueryNode;
use FQL\Sql\Builder\ExpressionCompiler;
use FQL\Sql\Printer\FqlPrinter;
use FQL\Sql\Printer\UnprintableNodeException;
use FQL\Sql\Runtime\ExpressionEvaluator;
use FQL\Traits\Helpers\EnhancedNestedArrayAccessor;

/**
 * The ON condition of one JOIN, split for the hash join.
 *
 * Which table a column belongs to is decided once, from the condition alone, for every
 * comparison in it wherever it stands (under AND, OR, XOR or in parentheses):
 *  - a column starting with the JOIN alias belongs to the joined table, one starting
 *    with the FROM alias or the alias of an earlier JOIN to the tables before it;
 *  - an operand of a comparison with no prefixed column belongs to the other table
 *    than the other operand (`ON u.id = user_id` and `ON user_id = u.id` compare
 *    `users.id` with `orders.user_id`); when neither operand has a prefix, the first
 *    belongs to the tables before the join and the second to the joined table
 *    (`ON id = user_id`);
 *  - any other column without a prefix (compared with a literal, or in an operand
 *    mixing both tables) belongs to the tables before the join, as in WHERE.
 *
 * An `=` or `==` comparison of an expression of the joined table with one of the tables
 * before it never holds when one of the values is NULL or an empty string (`=` also
 * reads the strings `null` and `NULL` as NULL, as it does in WHERE), as in SQL.
 * Otherwise the comparisons evaluate as in WHERE.
 *
 * Every such comparison at the top level of the condition (joined by AND) is a key:
 * the right rows are stored in a hashmap under their key values and every left row
 * looks up only the rows with the same values; the rest of the condition is evaluated
 * for each pair the hashmap returns. A key value that the operator can find equal to
 * values of different kinds cannot be stored under one hashmap key; such a row is
 * compared one by one with the rows it can match: with `=`, `false` with the rows
 * whose value is 0 or an empty array, INF with the string `"INF"`, and `true` (equal
 * to almost any value), a float beyond 2^53 (equal to several integers) or an array
 * holding NULL or a boolean with every row of the other table. Without any key every
 * left row is compared with every right row.
 *
 * {@see matches()} evaluates the whole condition for one pair of rows; the hash join
 * returns exactly the pairs it accepts.
 *
 * @internal
 */
final class JoinCondition
{
    use EnhancedNestedArrayAccessor;

    private const SIDE_LEFT = 'left';
    private const SIDE_RIGHT = 'right';
    private const SIDE_CONSTANT = 'constant';
    private const SIDE_BOTH = 'both';

    /** The first segment of a column path: a backticked key or a plain one. */
    private const FIRST_SEGMENT = '/^\s*(?:`([^`]+)`|([^.`\[\]]+))/';

    /** Floats below this magnitude convert to and from integers exactly (2^53). */
    private const EXACT_FLOAT_LIMIT = 9007199254740992.0;

    /** The keys of the values `=` finds equal to `false`: 0 and an empty array. */
    private const FALSE_KEYS = ['n:0', 'a:'];

    /**
     * Per comparison in the condition (by object id), the side of each operand, whether
     * the operand reads the right row for its columns without a prefix, and whether the
     * comparison is an `=` or `==` between the two tables.
     *
     * @var array<int, array{left: string, right: string, leftOwn: bool, rightOwn: bool, cross: bool}>
     */
    private array $comparisons = [];

    /**
     * @var list<array{
     *     left: ExpressionNode,
     *     right: ExpressionNode,
     *     operator: Enum\Operator,
     *     rightOwn: bool,
     *     leftPath: ?string,
     *     rightPath: ?string
     * }>
     */
    private array $keys = [];

    private ?ConditionGroupNode $residual = null;

    /**
     * @param string[] $leftAliases the FROM alias and the aliases of the earlier JOINs
     */
    public function __construct(
        private readonly ConditionGroupNode $condition,
        private readonly string $alias,
        private readonly array $leftAliases,
        private readonly ExpressionEvaluator $evaluator = new ExpressionEvaluator()
    ) {
        $this->resolveGroup($condition);

        $residual = [];
        foreach (self::conjuncts($condition) as $part) {
            $key = $part instanceof ConditionExpressionNode ? $this->key($part) : null;
            if ($key !== null) {
                $this->keys[] = $key;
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
     * The key values of a row of the tables before the join.
     *
     * @param array<int|string, mixed> $leftRow
     * @return list<mixed>
     */
    public function leftValues(array $leftRow): array
    {
        $values = [];
        foreach ($this->keys as $key) {
            $values[] = $key['leftPath'] !== null
                ? $this->accessNestedValue($leftRow, $key['leftPath'], false)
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
        $values = [];
        foreach ($this->keys as $key) {
            $path = $key['rightPath'];
            if ($path !== null) {
                $values[] = $path === '' ? $rightRow : $this->accessNestedValue($rightRow, $path, false);
                continue;
            }
            $values[] = $this->evaluator->evaluate(
                $key['right'],
                $key['rightOwn'] ? $this->rightItem($rightRow) : [$this->alias => $rightRow]
            );
        }
        return $values;
    }

    /**
     * The hashmap key of a row's key values:
     *  - a string: every row with the same string satisfies the key comparisons with
     *    it, and no row with another string does;
     *  - null: the row matches nothing (a value NULL or an empty string);
     *  - a list of strings: the values cannot be stored under one key, but match only
     *    rows stored under one of these keys (with `=`, `false` equals 0 and an empty
     *    array) or rows without a key of their own; compare them by {@see keysMatch()};
     *  - false: the values may match any row (with `=`, `true` equals almost any value);
     *    compare every row by {@see keysMatch()}.
     *
     * @param list<mixed> $values
     * @return string|list<string>|false|null
     */
    public function hashKey(array $values): string|array|false|null
    {
        if (count($this->keys) === 1) {
            return $this->hashPart($this->keys[0]['operator'], $values[0]);
        }

        $keys = [''];
        $listed = false;
        $loose = false;
        foreach ($this->keys as $index => $condition) {
            $part = $this->hashPart($condition['operator'], $values[$index]);
            if ($part === null) {
                return null;
            }
            if ($part === false || $loose) {
                $loose = true;
                continue;
            }
            $listed = $listed || is_array($part);
            $next = [];
            foreach ($keys as $prefix) {
                foreach ((array) $part as $piece) {
                    // The length keeps the parts apart whatever characters a string holds.
                    $next[] = $prefix . strlen($piece) . '|' . $piece;
                }
            }
            $keys = $next;
        }

        if ($loose) {
            return false;
        }
        return $listed ? $keys : $keys[0];
    }

    /**
     * Whether the key values of a left and a right row satisfy the key comparisons:
     * `=` coerces as in WHERE, `==` compares types as well, and a value NULL or an
     * empty string matches nothing.
     *
     * @param list<mixed> $leftValues
     * @param list<mixed> $rightValues
     */
    public function keysMatch(array $leftValues, array $rightValues): bool
    {
        foreach ($this->keys as $index => $key) {
            if (!self::equal($key['operator'], $leftValues[$index], $rightValues[$index])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the rest of the condition (all but the keys) holds for a joined row.
     *
     * @param array<int|string, mixed> $joinedRow
     * @param array<int|string, mixed> $rightRow
     */
    public function residualMatches(array $joinedRow, array $rightRow): bool
    {
        if ($this->residual === null) {
            return true;
        }
        $rightItem = null;
        return $this->groupHolds($this->residual, $joinedRow, $rightRow, $rightItem);
    }

    /**
     * Whether the whole condition holds for a pair of rows, without the hashmap.
     *
     * @param array<int|string, mixed> $leftRow
     * @param array<int|string, mixed> $rightRow
     */
    public function matches(array $leftRow, array $rightRow): bool
    {
        $joinedRow = $leftRow;
        $joinedRow[$this->alias] = $rightRow;
        $rightItem = null;
        return $this->groupHolds($this->condition, $joinedRow, $rightRow, $rightItem);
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

    // ────────────────────────────────────────────────────────────────────────────────
    // Which table a column belongs to
    // ────────────────────────────────────────────────────────────────────────────────

    private function resolveGroup(ConditionGroupNode $group): void
    {
        foreach ($group->entries as $entry) {
            $condition = $entry['condition'];
            if ($condition instanceof ConditionGroupNode) {
                $this->resolveGroup($condition);
            } else {
                $this->resolveComparison($condition);
            }
        }
    }

    private function resolveComparison(ConditionExpressionNode $comparison): void
    {
        $leftColumns = $this->columnSides([$comparison->left]);
        $rightColumns = $this->columnSides(match (true) {
            $comparison->right instanceof ExpressionNode => [$comparison->right],
            is_array($comparison->right) => $comparison->right,
            default => [],
        });

        $leftSide = self::operandSide($leftColumns, $rightColumns, true);
        $rightSide = self::operandSide($rightColumns, $leftColumns, false);
        $equality = $comparison->operator === Enum\Operator::EQUAL
            || $comparison->operator === Enum\Operator::EQUAL_STRICT;

        $this->comparisons[spl_object_id($comparison)] = [
            'left' => $leftSide,
            'right' => $rightSide,
            'leftOwn' => $leftSide === self::SIDE_RIGHT && $leftColumns['unprefixed'],
            'rightOwn' => $rightSide === self::SIDE_RIGHT && $rightColumns['unprefixed'],
            'cross' => $equality && (
                ($leftSide === self::SIDE_LEFT && $rightSide === self::SIDE_RIGHT)
                || ($leftSide === self::SIDE_RIGHT && $rightSide === self::SIDE_LEFT)
            ),
        ];
    }

    /**
     * The tables the prefixed columns of an operand belong to, and whether it has a
     * column without a prefix.
     *
     * @param ExpressionNode[] $expressions
     * @return array{prefixed: array<string, true>, unprefixed: bool}
     */
    private function columnSides(array $expressions): array
    {
        $prefixed = [];
        $unprefixed = false;
        foreach ($expressions as $expression) {
            foreach (self::columns($expression) as $column) {
                if (self::isQuotedName($column->name)) {
                    // A quoted string, not a column.
                    continue;
                }
                $segment = self::firstSegment($column->name);
                if ($segment === $this->alias) {
                    $prefixed[self::SIDE_RIGHT] = true;
                } elseif (in_array($segment, $this->leftAliases, true)) {
                    $prefixed[self::SIDE_LEFT] = true;
                } else {
                    $unprefixed = true;
                }
            }
        }
        return ['prefixed' => $prefixed, 'unprefixed' => $unprefixed];
    }

    /**
     * @param array{prefixed: array<string, true>, unprefixed: bool} $own
     * @param array{prefixed: array<string, true>, unprefixed: bool} $other
     */
    private static function operandSide(array $own, array $other, bool $first): string
    {
        $prefixed = $own['prefixed'];
        if (count($prefixed) === 2) {
            return self::SIDE_BOTH;
        }
        if ($prefixed !== []) {
            return array_key_first($prefixed);
        }
        if (!$own['unprefixed']) {
            return self::SIDE_CONSTANT;
        }

        // Only columns without a prefix: they belong to the other table than the other
        // operand, or, when that has no prefix either, to the side the operand stands on.
        return match (true) {
            array_keys($other['prefixed']) === [self::SIDE_LEFT] => self::SIDE_RIGHT,
            array_keys($other['prefixed']) === [self::SIDE_RIGHT] => self::SIDE_LEFT,
            $other['prefixed'] === [] && $other['unprefixed'] => $first ? self::SIDE_LEFT : self::SIDE_RIGHT,
            default => self::SIDE_LEFT,
        };
    }

    /**
     * The comparison as a key – the expression of the tables before the join, the
     * one of the joined table and the operator – or null when it is not one.
     *
     * @return array{
     *     left: ExpressionNode,
     *     right: ExpressionNode,
     *     operator: Enum\Operator,
     *     rightOwn: bool,
     *     leftPath: ?string,
     *     rightPath: ?string
     * }|null
     */
    private function key(ConditionExpressionNode $comparison): ?array
    {
        $info = $this->comparisons[spl_object_id($comparison)];
        if (!$info['cross'] || !$comparison->right instanceof ExpressionNode) {
            return null;
        }

        // `=` and `==` are symmetric, so the operands can swap sides as they are.
        [$left, $right, $rightOwn] = $info['left'] === self::SIDE_LEFT
            ? [$comparison->left, $comparison->right, $info['rightOwn']]
            : [$comparison->right, $comparison->left, $info['leftOwn']];

        return [
            'left' => $left,
            'right' => $right,
            'operator' => $comparison->operator,
            'rightOwn' => $rightOwn,
            'leftPath' => self::directPath($left, null),
            'rightPath' => self::directPath($right, $this->alias),
        ];
    }

    // ────────────────────────────────────────────────────────────────────────────────
    // Evaluation
    // ────────────────────────────────────────────────────────────────────────────────

    /**
     * Folds the group as {@see ExpressionEvaluator::evaluateGroup()} does: from left to
     * right, AND, OR and XOR with the same precedence.
     *
     * @param array<int|string, mixed> $joinedRow
     * @param array<int|string, mixed> $rightRow
     * @param array<int|string, mixed>|null $rightItem built on first use
     */
    private function groupHolds(ConditionGroupNode $group, array $joinedRow, array $rightRow, ?array &$rightItem): bool
    {
        $result = null;
        foreach ($group->entries as $entry) {
            $condition = $entry['condition'];
            $current = $condition instanceof ConditionGroupNode
                ? $this->groupHolds($condition, $joinedRow, $rightRow, $rightItem)
                : $this->comparisonHolds($condition, $joinedRow, $rightRow, $rightItem);
            $result = $entry['logical']->evaluate($result, $current);
        }
        return $result ?? true;
    }

    /**
     * Evaluates a comparison as {@see ExpressionEvaluator::evaluateCondition()} does,
     * with every operand read from the table it belongs to.
     *
     * @param array<int|string, mixed> $joinedRow
     * @param array<int|string, mixed> $rightRow
     * @param array<int|string, mixed>|null $rightItem
     */
    private function comparisonHolds(
        ConditionExpressionNode $comparison,
        array $joinedRow,
        array $rightRow,
        ?array &$rightItem
    ): bool {
        $info = $this->comparisons[spl_object_id($comparison)];

        $item = $info['leftOwn'] ? ($rightItem ??= $this->rightItem($rightRow)) : $joinedRow;
        $leftValue = $this->evaluator->evaluate($comparison->left, $item);

        $right = $comparison->right;
        if ($right instanceof Enum\Type) {
            $rightValue = $right;
        } else {
            $item = $info['rightOwn'] ? ($rightItem ??= $this->rightItem($rightRow)) : $joinedRow;
            if (is_array($right)) {
                $rightValue = [];
                foreach ($right as $node) {
                    $rightValue[] = $this->evaluator->evaluate($node, $item);
                }
            } else {
                $rightValue = $this->evaluator->evaluate($right, $item);
            }
        }

        return $info['cross']
            ? self::equal($comparison->operator, $leftValue, $rightValue)
            : $comparison->operator->evaluate($leftValue, $rightValue);
    }

    /**
     * The right row as an operand of the joined table reads it: its columns by name,
     * and through the JOIN alias.
     *
     * @param array<int|string, mixed> $rightRow
     * @return array<int|string, mixed>
     */
    private function rightItem(array $rightRow): array
    {
        return [$this->alias => $rightRow] + $rightRow;
    }

    /**
     * An `=` or `==` between the two tables: false when a value is NULL or an empty
     * string, else as in WHERE.
     */
    private static function equal(Enum\Operator $operator, mixed $left, mixed $right): bool
    {
        return !self::isNullKey($operator, $left)
            && !self::isNullKey($operator, $right)
            && $operator->evaluate($left, $right);
    }

    private static function isNullKey(Enum\Operator $operator, mixed $value): bool
    {
        return $value === null
            || $value === ''
            || ($operator === Enum\Operator::EQUAL && ($value === 'null' || $value === 'NULL'));
    }

    // ────────────────────────────────────────────────────────────────────────────────
    // Hashmap keys
    // ────────────────────────────────────────────────────────────────────────────────

    /**
     * One key value for the hashmap, as {@see hashKey()} describes it.
     *
     * @return string|list<string>|false|null
     */
    private function hashPart(Enum\Operator $operator, mixed $value): string|array|false|null
    {
        return $operator === Enum\Operator::EQUAL ? self::loosePart($value) : self::strictPart($value);
    }

    /**
     * `=` coerces strings as {@see Enum\Type::matchByString()} reads them and compares
     * the results with PHP `==`. Numbers share a key by value (`"1"`, `1`, `1.0` and
     * `"01"`), any other string is a key of its own. `false` equals 0 and an empty
     * array, INF the string `"INF"`, NaN only `true`; `true` equals almost any value,
     * and a float beyond 2^53 several integers.
     *
     * @return string|list<string>|false|null
     */
    private static function loosePart(mixed $value): string|array|false|null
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
            is_float($value) && is_nan($value) => [],
            is_float($value) && is_infinite($value) => [$value > 0 ? 's:INF' : 's:-INF'],
            is_float($value) => self::numberPart($value),
            is_string($value) => self::stringPart($value),
            is_array($value) => self::arrayPart($value),
            $value === false => self::FALSE_KEYS,
            default => false,
        };
    }

    /**
     * A string as PHP `==` compares it: a numeric one (`"1."` left over by the
     * coercion, or inside an array) by its number, any other byte for byte.
     */
    private static function stringPart(string $value): string|false
    {
        if (!is_numeric($value)) {
            return 's:' . $value;
        }
        $number = $value + 0;
        return is_int($number) ? 'n:' . $number : self::numberPart($number);
    }

    /**
     * A float by its value, the same key as the integer it equals; false beyond 2^53,
     * where one float equals several integers, and for INF and NaN.
     */
    private static function numberPart(float $value): string|false
    {
        if (!(abs($value) < self::EXACT_FLOAT_LIMIT)) {
            return false;
        }
        if ($value == floor($value)) {
            return 'n:' . (int) $value;
        }
        // 17 significant digits tell every two floats apart.
        return 'n:' . sprintf('%.17G', $value);
    }

    /**
     * An array as PHP `==` compares it: the same keys with equal values, in any order.
     * Its values are compared by `==` without the coercion of strings; NULL and a
     * boolean equal values of other kinds, so an array holding one has no key.
     *
     * @param array<int|string, mixed> $value
     */
    private static function arrayPart(array $value): string|false
    {
        $parts = [];
        foreach ($value as $key => $item) {
            $part = match (true) {
                is_int($item) => 'n:' . $item,
                is_float($item) => self::numberPart($item),
                is_string($item) => self::stringPart($item),
                is_array($item) => self::arrayPart($item),
                default => false,
            };
            if ($part === false) {
                return false;
            }
            $parts[(is_int($key) ? 'i' : 's') . $key] = $part;
        }
        ksort($parts, SORT_STRING);

        $key = 'a:';
        foreach ($parts as $name => $part) {
            $key .= strlen($name) . '|' . $name . strlen($part) . '|' . $part;
        }
        return $key;
    }

    /**
     * `==` compares type and value, so every value keeps its type in the key: the
     * string `"NULL"` is a string, `"1"` and `1` differ.
     */
    private static function strictPart(mixed $value): string|false|null
    {
        if ($value === null || $value === '' || (is_float($value) && is_nan($value))) {
            return null;
        }
        return self::strictValuePart($value);
    }

    private static function strictValuePart(mixed $value): string|false
    {
        return match (true) {
            $value === null => 'z',
            is_bool($value) => 'b:' . (int) $value,
            is_int($value) => 'i:' . $value,
            is_float($value) => match (true) {
                is_nan($value) => false,
                // -0.0 === 0.0
                $value == 0.0 => 'd:0',
                // sprintf() before PHP 8.3 writes -INF as INF.
                is_infinite($value) => $value > 0 ? 'd:INF' : 'd:-INF',
                default => 'd:' . sprintf('%.17G', $value),
            },
            is_string($value) => 's:' . $value,
            is_array($value) => self::strictArrayPart($value),
            default => false,
        };
    }

    /**
     * An array as `===` compares it: the same keys with identical values, in the same
     * order.
     *
     * @param array<int|string, mixed> $value
     */
    private static function strictArrayPart(array $value): string|false
    {
        $key = 'a:';
        foreach ($value as $name => $item) {
            $part = self::strictValuePart($item);
            if ($part === false) {
                return false;
            }
            $name = (is_int($name) ? 'i' : 's') . $name;
            $key .= strlen($name) . '|' . $name . strlen($part) . '|' . $part;
        }
        return $key;
    }

    // ────────────────────────────────────────────────────────────────────────────────
    // Column paths
    // ────────────────────────────────────────────────────────────────────────────────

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
}
