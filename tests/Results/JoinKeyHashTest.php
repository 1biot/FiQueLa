<?php

namespace Results;

use FQL\Enum\Operator;
use FQL\Results\JoinCondition;
use FQL\Sql\Provider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The hashmap keys of JOIN key values against the comparison they stand for: two values
 * with the same key always satisfy the comparison, two with different keys never do, a
 * value listing the keys it can match lists the key of every value it matches, and a
 * value that matches nothing has no key.
 */
class JoinKeyHashTest extends TestCase
{
    /**
     * Values of every kind a row can hold, including those PHP `==` finds equal across
     * kinds.
     *
     * @return array<string, mixed>
     */
    private static function values(): array
    {
        return [
            'int 0' => 0,
            'int 1' => 1,
            'int 2' => 2,
            'int -1' => -1,
            'int 10' => 10,
            'int 2^53' => 9007199254740992,
            'int 2^53+1' => 9007199254740993,
            'int max' => PHP_INT_MAX,
            'float 0.0' => 0.0,
            'float -0.0' => -0.0,
            'float 1.0' => 1.0,
            'float 1.5' => 1.5,
            'float -1.5' => -1.5,
            'float -0.1' => -0.1,
            'float 1e-300' => 1e-300,
            'float 0.1' => 0.1,
            'float 0.1+0.2' => 0.1 + 0.2,
            'float 2^53' => 9007199254740992.0,
            'float 1e20' => 1e20,
            'float INF' => INF,
            'float -INF' => -INF,
            'float NAN' => NAN,
            'true' => true,
            'false' => false,
            'null' => null,
            "''" => '',
            "'0'" => '0',
            "'1'" => '1',
            "'01'" => '01',
            "'1.0'" => '1.0',
            "'1.5'" => '1.5',
            "'1,5'" => '1,5',
            "'1.'" => '1.',
            "' 1'" => ' 1',
            "'1e1'" => '1e1',
            "'1e-1'" => '1e-1',
            "'1 000'" => '1 000',
            "'9007199254740993'" => '9007199254740993',
            "'12345678901234567890'" => '12345678901234567890',
            '"\'1\'"' => "'1'",
            '"\'abc\'"' => "'abc'",
            "'abc'" => 'abc',
            "'ABC'" => 'ABC',
            "'NULL'" => 'NULL',
            "'null'" => 'null',
            "'true'" => 'true',
            "'false'" => 'false',
            "'INF'" => 'INF',
            "'-INF'" => '-INF',
            "'NAN'" => 'NAN',
            "'a|b'" => 'a|b',
            "'3|n:1'" => '3|n:1',
            '[]' => [],
            '[1]' => [1],
            "['1']" => ['1'],
            '[1.0]' => [1.0],
            '[1, 2]' => [1, 2],
            '[2, 1]' => [2, 1],
            '[a=>1, b=>2]' => ['a' => 1, 'b' => 2],
            '[b=>2, a=>1]' => ['b' => 2, 'a' => 1],
            '[null]' => [null],
            '[true]' => [true],
            "['']" => [''],
            '[[1]]' => [[1]],
            "[['1']]" => [['1']],
            '[1=>a]' => [1 => 'a'],
            "['1'=>a]" => ['1' => 'a'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function operators(): array
    {
        return ['=' => ['='], '==' => ['==']];
    }

    #[DataProvider('operators')]
    public function testSameKeyIfAndOnlyIfTheComparisonHolds(string $operator): void
    {
        $condition = $this->condition("p.k $operator pr.k");
        $values = self::values();
        $keys = [];
        foreach ($values as $name => $value) {
            $keys[$name] = $condition->hashKey([$value]);
        }

        $failures = [];
        foreach ($values as $leftName => $left) {
            foreach ($values as $rightName => $right) {
                $failure = self::violation(
                    $keys[$leftName],
                    $keys[$rightName],
                    $condition->keysMatch([$left], [$right])
                );
                if ($failure !== null) {
                    $failures[] = "$leftName / $rightName: $failure";
                }
            }
        }

        $this->assertSame([], $failures);
    }

    /**
     * What is wrong with the keys of two values, given whether the comparison holds.
     *
     * @param string|list<string>|false|null $leftKey
     * @param string|list<string>|false|null $rightKey
     */
    private static function violation(string|array|false|null $leftKey, string|array|false|null $rightKey, bool $holds): ?string
    {
        if ($leftKey === null || $rightKey === null) {
            return $holds ? 'no key, but the comparison holds' : null;
        }
        if (is_string($leftKey) && is_string($rightKey)) {
            return ($leftKey === $rightKey) === $holds
                ? null
                : sprintf('keys %s, comparison %s', $leftKey === $rightKey ? 'equal' : 'differ', $holds ? 'holds' : 'fails');
        }
        foreach ([[$leftKey, $rightKey], [$rightKey, $leftKey]] as [$listed, $key]) {
            if (is_array($listed) && is_string($key) && $holds && !in_array($key, $listed, true)) {
                return "the comparison holds, but $key is not listed";
            }
        }
        return null;
    }

    public function testCompositeKeysUseTheOperatorOfEachPart(): void
    {
        $condition = $this->condition('p.a = pr.a AND p.b == pr.b');
        $values = array_values(self::values());

        $failures = 0;
        $compared = 0;
        foreach ($values as $i => $a) {
            foreach ([$values[($i * 7) % count($values)], $values[($i * 11 + 3) % count($values)]] as $b) {
                foreach ($values as $j => $c) {
                    $d = $values[($j * 5 + 1) % count($values)];
                    $compared++;
                    $failure = self::violation(
                        $condition->hashKey([$a, $b]),
                        $condition->hashKey([$c, $d]),
                        $condition->keysMatch([$a, $b], [$c, $d])
                    );
                    if ($failure !== null) {
                        $failures++;
                    }
                }
            }
        }

        $this->assertGreaterThan(5000, $compared);
        $this->assertSame(0, $failures);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function ordinaryKeys(): array
    {
        return [
            'int' => ['=', 15],
            'numeric string' => ['=', '15'],
            'decimal string' => ['=', '1,5'],
            'float' => ['=', 1.5],
            'string' => ['=', 'abc'],
            'quoted string' => ['=', "'abc'"],
            'array' => ['=', ['b' => 2, 'a' => [1, '2']]],
            'strict int' => ['==', 15],
            'strict string' => ['==', 'NULL'],
            'strict bool' => ['==', true],
            'strict float' => ['==', INF],
            'strict array' => ['==', [null, true, 'x']],
        ];
    }

    /**
     * Ordinary key values stay in the hashmap; only values that equal several keys are
     * compared one by one.
     */
    #[DataProvider('ordinaryKeys')]
    public function testOrdinaryValuesHaveAKey(string $operator, mixed $value): void
    {
        $this->assertIsString($this->condition("p.k $operator pr.k")->hashKey([$value]));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function valuesMatchingAnyKey(): array
    {
        return [
            'true' => [true],
            "'true'" => ['true'],
            'float 2^53' => [9007199254740992.0],
            'array with NULL' => [[null]],
            'array with a boolean' => [['a' => true]],
        ];
    }

    #[DataProvider('valuesMatchingAnyKey')]
    public function testValuesMatchingAnyKeyHaveNone(mixed $value): void
    {
        $this->assertFalse($this->condition('p.k = pr.k')->hashKey([$value]));
    }

    /**
     * @return array<string, array{mixed, list<string>}>
     */
    public static function valuesListingTheirKeys(): array
    {
        return [
            'false: 0 and an empty array' => [false, ['n:0', 'a:']],
            "'false'" => ['false', ['n:0', 'a:']],
            'INF: the string "INF"' => [INF, ['s:INF']],
            '-INF' => [-INF, ['s:-INF']],
            'NAN: no key, only true' => [NAN, []],
        ];
    }

    /**
     * @param list<string> $keys
     */
    #[DataProvider('valuesListingTheirKeys')]
    public function testValuesListTheKeysTheyCanMatch(mixed $value, array $keys): void
    {
        $condition = $this->condition('p.k = pr.k');
        $this->assertSame($keys, $condition->hashKey([$value]));
        foreach ($keys as $key) {
            $this->assertNotSame([], array_filter(
                self::values(),
                fn (mixed $other): bool => $condition->hashKey([$other]) === $key && $condition->keysMatch([$value], [$other])
            ), "nothing with the key $key matches");
        }
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function valuesMatchingNothing(): array
    {
        return [
            'null' => ['=', null],
            'empty string' => ['=', ''],
            "'NULL', which = reads as NULL" => ['=', 'NULL'],
            "'null'" => ['=', 'null'],
            'strict null' => ['==', null],
            'strict empty string' => ['==', ''],
            'strict NAN' => ['==', NAN],
        ];
    }

    #[DataProvider('valuesMatchingNothing')]
    public function testNullKeysMatchNothing(string $operator, mixed $value): void
    {
        $condition = $this->condition("p.k $operator pr.k");
        $this->assertNull($condition->hashKey([$value]));
        $this->assertFalse($condition->keysMatch([$value], [$value]));
    }

    public function testCompositeKeyWithANullPartMatchesNothing(): void
    {
        $condition = $this->condition('p.a = pr.a AND p.b = pr.b');
        $this->assertNull($condition->hashKey([true, null]));
        $this->assertNull($condition->hashKey([false, null]));
        $this->assertFalse($condition->hashKey([true, 1]));
        $this->assertFalse($condition->hashKey([false, true]));
        $this->assertSame(['3|n:03|n:5', '2|a:3|n:5'], $condition->hashKey([false, '5']));
        $this->assertSame(
            ['3|n:03|n:0', '3|n:02|a:', '2|a:3|n:0', '2|a:2|a:'],
            $condition->hashKey([false, false])
        );
        $this->assertSame($condition->hashKey(['1', 'abc']), $condition->hashKey([1.0, 'abc']));
        $this->assertNotSame($condition->hashKey(['a|b', 'c']), $condition->hashKey(['a', 'b|c']));
    }

    public function testKeysMatchComparesAsWhere(): void
    {
        $loose = $this->condition('p.k = pr.k');
        $strict = $this->condition('p.k == pr.k');
        foreach ([[true, 2], [false, '0'], ['1.', 1], ["'1'", 1], [9007199254740993, 9007199254740992.0]] as [$a, $b]) {
            $this->assertTrue(Operator::EQUAL->evaluate($a, $b));
            $this->assertTrue($loose->keysMatch([$a], [$b]));
            $this->assertFalse($strict->keysMatch([$a], [$b]));
        }
        $this->assertTrue($strict->keysMatch(['NULL'], ['NULL']));
        $this->assertFalse($strict->keysMatch(['NULL'], [null]));
    }

    private function condition(string $on): JoinCondition
    {
        return new JoinCondition(Provider::parseCondition($on), 'pr', ['p']);
    }
}
