<?php

namespace Results;

use FQL\Enum\Operator;
use FQL\Interface\Query;
use FQL\Query\Provider;
use FQL\Results\JoinCondition;
use FQL\Sql\Provider as SqlProvider;
use FQL\Stream\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The hash join against a nested-loop join written here: every left row compared with
 * every right row by {@see JoinCondition::matches()}, which uses the same column
 * resolution, operators and NULL rule but no hashmap. The rows of both, with how many
 * times each comes, must be the same.
 *
 * The data mixes values PHP `==` finds equal across kinds (booleans, numeric strings,
 * floats beyond 2^53, arrays with the keys in another order), NULL, missing fields,
 * empty strings, duplicate keys, identical right rows and rows of different fields.
 */
class JoinReferenceTest extends TestCase
{
    private const SEED = 20261212;

    private const TYPES = ['inner', 'left', 'right', 'full'];

    /**
     * @return array<string, string>
     */
    private static function conditions(): array
    {
        return [
            'loose key' => 'p.k = pr.k',
            'loose key, reversed' => 'pr.k = p.k',
            'strict key' => 'p.k == pr.k',
            'loose and strict key' => 'p.k = pr.k AND p.g == pr.g',
            'two loose keys' => 'p.k = pr.k AND pr.g = p.g',
            'key, the rest rejects some pairs' => 'p.k = pr.k AND pr.v > 2',
            'key, the rest rejects every pair' => 'p.k = pr.k AND 1 = 0',
            'key, the rest compares both tables' => 'p.k = pr.k AND p.v != pr.v',
            'key OR a condition never true' => 'p.k = pr.k OR p.id != p.id',
            'key in parentheses' => '(p.k = pr.k)',
            'unprefixed column of the joined table' => 'p.k = k',
            'unprefixed column of the tables before' => 'k = pr.k',
            'no prefix on either side' => 'k = k',
            'OR of two keys' => 'p.k = pr.k OR p.g = pr.g',
            'no equality' => 'p.v < pr.v',
            'keys across fields' => 'p.g = pr.k AND p.k == pr.g',
            'expression key' => 'p.v + 1 = pr.v',
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function conditionsAndTypes(): array
    {
        $cases = [];
        foreach (self::conditions() as $name => $on) {
            foreach (self::TYPES as $type) {
                $cases["$name, $type"] = [$on, $type];
            }
        }
        return $cases;
    }

    #[DataProvider('conditionsAndTypes')]
    public function testHashJoinReturnsTheRowsOfANestedLoop(string $on, string $type): void
    {
        [$leftRows, $rightRows] = self::dataset(self::SEED, 40, 40);

        $this->assertSameRows(
            self::reference($leftRows, $rightRows, $type, $on),
            self::join($leftRows, $rightRows, $type, $on)
        );
    }

    /**
     * Conditions that differ only in whether a key is looked up in the hashmap give the
     * same rows.
     */
    public function testEquivalentConditionsGiveTheSameRows(): void
    {
        [$leftRows, $rightRows] = self::dataset(self::SEED + 1, 40, 40);
        $equivalent = ['p.k = pr.k', 'pr.k = p.k', 'p.k = pr.k OR p.id != p.id', '(p.k = pr.k)', 'p.k = k', 'k = k'];

        foreach (self::TYPES as $type) {
            $expected = self::multiset(self::join($leftRows, $rightRows, $type, $equivalent[0]));
            $this->assertNotSame([], $expected);
            foreach (array_slice($equivalent, 1) as $on) {
                $this->assertSame($expected, self::multiset(self::join($leftRows, $rightRows, $type, $on)), "$type JOIN ON $on");
            }
        }
    }

    /**
     * Mostly ordinary keys with a few that the hashmap cannot hold.
     */
    public function testFewLooseKeysAmongManyOrdinaryOnes(): void
    {
        mt_srand(self::SEED + 2);
        $leftRows = [];
        $rightRows = [];
        for ($i = 0; $i < 200; $i++) {
            $leftRows[] = ['id' => $i, 'k' => mt_rand(0, 60), 'v' => mt_rand(0, 5)];
            $rightRows[] = ['rid' => $i, 'k' => (string) mt_rand(0, 60), 'v' => mt_rand(0, 5)];
        }
        $leftRows[17]['k'] = true;
        $leftRows[18]['k'] = false;
        $rightRows[33]['k'] = true;
        $rightRows[34]['k'] = 9007199254740992.0;

        foreach (self::TYPES as $type) {
            foreach (['p.k = pr.k', 'p.k = pr.k AND p.v <= pr.v'] as $on) {
                $this->assertSameRows(
                    self::reference($leftRows, $rightRows, $type, $on),
                    self::join($leftRows, $rightRows, $type, $on)
                );
            }
        }
    }

    /**
     * @return array<string, array{int, int, string}>
     */
    public static function emptyTables(): array
    {
        $cases = [];
        foreach (self::TYPES as $type) {
            $cases["empty left, $type"] = [0, 5, $type];
            $cases["empty right, $type"] = [5, 0, $type];
            $cases["both empty, $type"] = [0, 0, $type];
        }
        return $cases;
    }

    #[DataProvider('emptyTables')]
    public function testEmptyTables(int $leftCount, int $rightCount, string $type): void
    {
        [$leftRows, $rightRows] = self::dataset(self::SEED + 3, $leftCount, $rightCount, false);

        $this->assertSameRows(
            self::reference($leftRows, $rightRows, $type, 'p.k = pr.k'),
            self::join($leftRows, $rightRows, $type, 'p.k = pr.k')
        );
    }

    public function testSecondJoinOnTheFirstOne(): void
    {
        [$leftRows, $rightRows] = self::dataset(self::SEED + 4, 30, 30);
        [, $thirdRows] = self::dataset(self::SEED + 5, 0, 30);

        foreach (self::TYPES as $type) {
            $first = self::referenceRows(self::withFromAlias($leftRows), $rightRows, 'inner', 'p.k = pr.k', 'pr', ['p']);
            $expected = self::withoutFromAlias(
                self::referenceRows($first, $thirdRows, $type, 'q.g = pr.g AND q.v >= p.v', 'q', ['p', 'pr'])
            );

            $query = self::source($leftRows)->from('*')->as('p')
                ->innerJoin(self::source($rightRows), 'pr')->on('p.k = pr.k');
            $query = self::typedJoin($query, self::source($thirdRows), $type, 'q')->on('q.g = pr.g AND q.v >= p.v');

            $this->assertSameRows($expected, iterator_to_array($query->execute()->fetchAll(), false));
        }
    }

    public function testFluentKeysAndParsedFqlGiveTheRowsOfANestedLoop(): void
    {
        [$leftRows, $rightRows] = self::dataset(self::SEED + 6, 30, 30);
        $dir = sys_get_temp_dir() . '/fql-join-reference-' . uniqid();
        mkdir($dir);
        file_put_contents("$dir/left.json", self::json($leftRows));
        file_put_contents("$dir/right.json", self::json($rightRows));

        try {
            foreach (self::TYPES as $type) {
                $expected = self::reference($leftRows, $rightRows, $type, 'p.k = pr.k AND p.g == pr.g');

                $fluent = self::typedJoin(self::source($leftRows)->from('*')->as('p'), self::source($rightRows), $type, 'pr')
                    ->on('p.k', Operator::EQUAL, 'pr.k')
                    ->on('pr.g', Operator::EQUAL_STRICT, 'p.g');
                $this->assertSameRows($expected, iterator_to_array($fluent->execute()->fetchAll(), false));

                $sql = sprintf(
                    'SELECT * FROM json(%s/left.json) AS p %s JOIN json(%s/right.json) AS pr ON pr.k = p.k AND pr.g == p.g',
                    $dir,
                    strtoupper($type),
                    $dir
                );
                $this->assertSameRows($expected, iterator_to_array(Provider::fql($sql)->execute()->fetchAll(), false));
            }
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    /**
     * @param list<array<int|string, mixed>> $expected
     * @param list<array<int|string, mixed>> $actual
     */
    private function assertSameRows(array $expected, array $actual): void
    {
        $this->assertSame(self::multiset($expected), self::multiset($actual));
    }

    /**
     * Key values, mostly ordinary, with every kind PHP `==` compares across kinds.
     *
     * @return list<mixed>
     */
    private static function pool(): array
    {
        return [
            1, 1, 2, 2, 3, 4, 5, '1', '2', '3', '01', 1.0, 2.0, 2.5, '2.5', '2,5', 'a', 'a', 'b', 'A',
            0, '0', -0.0, true, false, null, '', 'NULL', 'null', 'true', 'false', "'1'", '1.', '1e0',
            [], [1], ['1'], ['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1], [null], [true],
            9007199254740993, 9007199254740992.0, 1e20,
        ];
    }

    /**
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private static function dataset(int $seed, int $leftCount, int $rightCount, bool $duplicates = true): array
    {
        mt_srand($seed);
        $pool = self::pool();
        $rows = function (int $count, string $id) use ($pool): array {
            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $row = [$id => $i];
                // A field is missing in some rows, and some rows have one more.
                if (mt_rand(0, 9) > 0) {
                    $row['k'] = $pool[mt_rand(0, count($pool) - 1)];
                }
                if (mt_rand(0, 9) > 0) {
                    $row['g'] = $pool[mt_rand(0, count($pool) - 1)];
                }
                $row['v'] = mt_rand(0, 5);
                if (mt_rand(0, 4) === 0) {
                    $row['extra'] = 'x' . $i;
                }
                $rows[] = $row;
            }
            return $rows;
        };

        $leftRows = $rows($leftCount, 'id');
        $rightRows = $rows($rightCount, 'rid');
        if ($duplicates && $rightRows !== []) {
            // Identical right rows.
            $rightRows[] = $rightRows[0];
            $rightRows[] = $rightRows[1];
            $rightRows[] = $rightRows[1];
        }

        // The rows as the JSON source reads them back.
        return [self::decode($leftRows), self::decode($rightRows)];
    }

    /**
     * @param list<array<string, mixed>> $leftRows
     * @param list<array<string, mixed>> $rightRows
     * @return list<array<int|string, mixed>>
     */
    private static function join(array $leftRows, array $rightRows, string $type, string $on): array
    {
        $query = self::typedJoin(self::source($leftRows)->from('*')->as('p'), self::source($rightRows), $type, 'pr');
        return iterator_to_array($query->on($on)->execute()->fetchAll(), false);
    }

    /**
     * The nested loop: FROM the left rows AS p, JOIN the right rows AS pr, as a query
     * without SELECT returns it.
     *
     * @param list<array<string, mixed>> $leftRows
     * @param list<array<string, mixed>> $rightRows
     * @return list<array<int|string, mixed>>
     */
    private static function reference(array $leftRows, array $rightRows, string $type, string $on): array
    {
        return self::withoutFromAlias(
            self::referenceRows(self::withFromAlias($leftRows), $rightRows, $type, $on, 'pr', ['p'])
        );
    }

    /**
     * @param list<array<int|string, mixed>> $leftRows rows of the tables before the join
     * @param list<array<int|string, mixed>> $rightRows
     * @param string[] $leftAliases
     * @return list<array<int|string, mixed>>
     */
    private static function referenceRows(
        array $leftRows,
        array $rightRows,
        string $type,
        string $on,
        string $alias,
        array $leftAliases
    ): array {
        $condition = new JoinCondition(SqlProvider::parseCondition($on), $alias, $leftAliases);
        $keepLeft = $type === 'left' || $type === 'full';
        $keepRight = $type === 'right' || $type === 'full';

        $fields = [];
        foreach ($rightRows as $rightRow) {
            $fields += $rightRow;
        }
        $nullRight = array_fill_keys(array_keys($fields), null);
        $fields = [];
        foreach ($leftRows as $leftRow) {
            $fields += $leftRow;
        }
        $nullLeft = array_fill_keys(array_keys($fields), null);

        $rows = [];
        $matchedRight = [];
        foreach ($leftRows as $leftRow) {
            $matched = false;
            foreach ($rightRows as $index => $rightRow) {
                if ($condition->matches($leftRow, $rightRow)) {
                    $row = $leftRow;
                    $row[$alias] = $rightRow;
                    $rows[] = $row;
                    $matched = true;
                    $matchedRight[$index] = true;
                }
            }
            if (!$matched && $keepLeft) {
                $row = $leftRow;
                $row[$alias] = $nullRight;
                $rows[] = $row;
            }
        }

        if ($keepRight) {
            foreach ($rightRows as $index => $rightRow) {
                if (!isset($matchedRight[$index])) {
                    $row = $nullLeft;
                    $row[$alias] = $rightRow;
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * The rows as the FROM alias wraps them in the stream.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<int|string, mixed>>
     */
    private static function withFromAlias(array $rows): array
    {
        return array_map(fn (array $row): array => ['p' => $row] + $row, $rows);
    }

    /**
     * @param list<array<int|string, mixed>> $rows
     * @return list<array<int|string, mixed>>
     */
    private static function withoutFromAlias(array $rows): array
    {
        return array_map(function (array $row): array {
            unset($row['p']);
            return $row;
        }, $rows);
    }

    private static function typedJoin(Query $query, Query $joined, string $type, string $alias): Query
    {
        return match ($type) {
            'left' => $query->leftJoin($joined, $alias),
            'right' => $query->rightJoin($joined, $alias),
            'full' => $query->fullJoin($joined, $alias),
            default => $query->innerJoin($joined, $alias),
        };
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function source(array $rows): Query
    {
        return Json::string(self::json($rows))->query();
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function json(array $rows): string
    {
        return (string) json_encode($rows, JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function decode(array $rows): array
    {
        /** @var list<array<string, mixed>> $decoded */
        $decoded = json_decode(self::json($rows), true);
        return $decoded;
    }

    /**
     * The rows as a sorted list, so that order does not matter but multiplicity does.
     *
     * @param list<array<int|string, mixed>> $rows
     * @return list<string>
     */
    private static function multiset(array $rows): array
    {
        $serialized = array_map('serialize', $rows);
        sort($serialized);
        return $serialized;
    }
}
