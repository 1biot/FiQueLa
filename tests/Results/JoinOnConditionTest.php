<?php

namespace Results;

use FQL\Enum\Operator;
use FQL\Exception\AliasException;
use FQL\Exception\JoinException;
use FQL\Query\Provider;
use FQL\Results\JoinCondition;
use FQL\Stream\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * JOIN ON as a whole condition: either order of the sides, any operator, AND/OR,
 * literals and expressions; RIGHT and FULL JOIN rows; SELECT * with a FROM alias;
 * alias clashes.
 */
class JoinOnConditionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fql-join-on-' . uniqid();
        mkdir($this->dir);
        $this->write('products.json', [
            ['id' => 1, 'name' => 'Bike', 'category' => 'sport'],
            ['id' => 2, 'name' => 'Helmet', 'category' => 'sport'],
            ['id' => 3, 'name' => 'Tent', 'category' => 'outdoor'],
            ['id' => 4, 'name' => 'No price', 'category' => 'misc'],
        ]);
        $this->write('pricelist.json', [
            ['id' => 10, 'productId' => 1, 'price' => 15000, 'currency' => 'CZK'],
            ['id' => 11, 'productId' => 2, 'price' => 1200, 'currency' => 'CZK'],
            ['id' => 12, 'productId' => 2, 'price' => 50, 'currency' => 'EUR'],
            ['id' => 13, 'productId' => 3, 'price' => 3500, 'currency' => 'CZK'],
            ['id' => 14, 'productId' => 99, 'price' => 1, 'currency' => 'CZK'],
        ]);
        $this->write('categories.json', [
            ['code' => 'sport', 'title' => 'Sport'],
            ['code' => 'outdoor', 'title' => 'Outdoor'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function onInEitherOrder(): array
    {
        return [
            'joined table second' => ['ON p.id = pr.productId'],
            'joined table first' => ['ON pr.productId = p.id'],
            'unprefixed joined column second' => ['ON p.id = productId'],
            'unprefixed joined column first' => ['ON productId = p.id'],
            'backticked segments' => ['ON `pr`.`productId` = `p`.id'],
        ];
    }

    #[DataProvider('onInEitherOrder')]
    public function testSidesOfOnInEitherOrder(string $on): void
    {
        $rows = $this->rows("SELECT p.name, pr.price FROM {P} AS p JOIN {L} AS pr $on");

        $this->assertSame([
            ['p.name' => 'Bike', 'pr.price' => 15000],
            ['p.name' => 'Helmet', 'pr.price' => 1200],
            ['p.name' => 'Helmet', 'pr.price' => 50],
            ['p.name' => 'Tent', 'pr.price' => 3500],
        ], $rows);
    }

    public function testLeftJoinWithTheJoinedTableFirst(): void
    {
        $rows = $this->rows('SELECT p.name, pr.price FROM {P} AS p LEFT JOIN {L} AS pr ON pr.productId = p.id');

        $this->assertSame(
            [15000, 1200, 50, 3500, null],
            array_column($rows, 'pr.price')
        );
    }

    public function testUnprefixedColumnsKeepTheLeftToRightReading(): void
    {
        $rows = $this->rows('SELECT name, pr.price FROM {P} JOIN {L} AS pr ON id = productId');

        $this->assertSame([15000, 1200, 50, 3500], array_column($rows, 'pr.price'));
    }

    public function testFluentOnWithTheJoinedTableFirst(): void
    {
        $rows = iterator_to_array($this->products()
            ->select('p.name, pr.price')
            ->innerJoin($this->pricelist(), 'pr')->on('pr.productId', Operator::EQUAL, 'p.id')
            ->execute()
            ->fetchAll(), false);

        $this->assertSame([15000, 1200, 50, 3500], array_column($rows, 'pr.price'));
    }

    public function testSecondJoinAndCteWithTheJoinedTableFirst(): void
    {
        $rows = $this->rows(
            'SELECT p.name, pr.price, c.title FROM {P} AS p'
            . ' JOIN {L} AS pr ON pr.productId = p.id JOIN {C} AS c ON c.code = p.category'
        );
        $this->assertSame(['Sport', 'Sport', 'Sport', 'Outdoor'], array_column($rows, 'c.title'));

        $rows = $this->rows(
            'WITH prices AS (SELECT productId, price FROM {L})'
            . ' SELECT p.name, x.price FROM {P} AS p JOIN prices AS x ON x.productId = p.id'
        );
        $this->assertSame([15000, 1200, 50, 3500], array_column($rows, 'x.price'));
    }

    public function testRightJoinKeepsTheLeftTableAtTheTopOfTheRow(): void
    {
        $rows = $this->rows('SELECT * FROM {P} AS p RIGHT JOIN {L} AS pr ON p.id = pr.productId');

        $this->assertSame([
            ['id' => 1, 'name' => 'Bike', 'category' => 'sport', 'pr' => $this->price(10, 1, 15000, 'CZK')],
            ['id' => 2, 'name' => 'Helmet', 'category' => 'sport', 'pr' => $this->price(11, 2, 1200, 'CZK')],
            ['id' => 2, 'name' => 'Helmet', 'category' => 'sport', 'pr' => $this->price(12, 2, 50, 'EUR')],
            ['id' => 3, 'name' => 'Tent', 'category' => 'outdoor', 'pr' => $this->price(13, 3, 3500, 'CZK')],
            ['id' => null, 'name' => null, 'category' => null, 'pr' => $this->price(14, 99, 1, 'CZK')],
        ], $rows);
    }

    public function testRightJoinReturnsARightRowTheRestOfOnRejects(): void
    {
        $rows = $this->rows(
            "SELECT p.name, pr.id FROM {P} AS p RIGHT JOIN {L} AS pr ON p.id = pr.productId AND pr.currency = 'EUR'"
        );

        $this->assertSame([
            ['p.name' => 'Helmet', 'pr.id' => 12],
            ['p.name' => null, 'pr.id' => 10],
            ['p.name' => null, 'pr.id' => 11],
            ['p.name' => null, 'pr.id' => 13],
            ['p.name' => null, 'pr.id' => 14],
        ], $rows);
    }

    public function testFullJoinReturnsRightRowsWithoutAKey(): void
    {
        $this->write('keys.json', [
            ['id' => 20, 'productId' => 1.0],
            ['id' => 21, 'productId' => null],
            ['id' => 22, 'productId' => '2'],
            ['id' => 23],
            ['id' => 24, 'productId' => ''],
        ]);

        $rows = $this->rows('SELECT p.name, k.id FROM {P} AS p FULL JOIN json({DIR}/keys.json) AS k ON p.id = k.productId');

        $this->assertSame([
            ['p.name' => 'Bike', 'k.id' => 20],
            ['p.name' => 'Helmet', 'k.id' => 22],
            ['p.name' => 'Tent', 'k.id' => null],
            ['p.name' => 'No price', 'k.id' => null],
            ['p.name' => null, 'k.id' => 21],
            ['p.name' => null, 'k.id' => 23],
            ['p.name' => null, 'k.id' => 24],
        ], $rows);
    }

    public function testFullJoinWithoutAnEqualityKeepsUnmatchedRowsOfBothSides(): void
    {
        $rows = $this->rows('SELECT p.name, pr.id FROM {P} AS p FULL JOIN {L} AS pr ON pr.price > 10000 AND p.id < 2');

        $this->assertSame([
            ['p.name' => 'Bike', 'pr.id' => 10],
            ['p.name' => 'Helmet', 'pr.id' => null],
            ['p.name' => 'Tent', 'pr.id' => null],
            ['p.name' => 'No price', 'pr.id' => null],
            ['p.name' => null, 'pr.id' => 11],
            ['p.name' => null, 'pr.id' => 12],
            ['p.name' => null, 'pr.id' => 13],
            ['p.name' => null, 'pr.id' => 14],
        ], $rows);
    }

    public function testNullKeysDoNotMatch(): void
    {
        $this->write('left.json', [['id' => 1, 'code' => null], ['id' => 2, 'code' => 'a']]);
        $this->write('right.json', [['code' => null, 'v' => 'null'], ['code' => 'a', 'v' => 'a']]);

        $rows = $this->rows('SELECT l.id, r.v FROM json({DIR}/left.json) AS l LEFT JOIN json({DIR}/right.json) AS r ON l.code = r.code');

        $this->assertSame([['l.id' => 1, 'r.v' => null], ['l.id' => 2, 'r.v' => 'a']], $rows);
    }

    public function testStrictEqualityComparesTypes(): void
    {
        $this->write('strings.json', [['productId' => '1', 'v' => 'string'], ['productId' => 2, 'v' => 'int']]);

        $loose = $this->rows('SELECT p.id, s.v FROM {P} AS p JOIN json({DIR}/strings.json) AS s ON p.id = s.productId');
        $strict = $this->rows('SELECT p.id, s.v FROM {P} AS p JOIN json({DIR}/strings.json) AS s ON p.id == s.productId');

        $this->assertSame(['string', 'int'], array_column($loose, 's.v'));
        $this->assertSame(['int'], array_column($strict, 's.v'));
    }

    /**
     * @return array<string, array{string, list<array<string, mixed>>}>
     */
    public static function wholeConditions(): array
    {
        return [
            'AND with a literal' => [
                "ON p.id = pr.productId AND pr.currency = 'CZK'",
                [['Bike', 15000], ['Helmet', 1200], ['Tent', 3500]],
            ],
            'OR in parentheses' => [
                "ON pr.productId = p.id AND (pr.currency = 'EUR' OR pr.price > 10000)",
                [['Bike', 15000], ['Helmet', 50]],
            ],
            'expression' => [
                'ON p.id = pr.productId - 0 AND pr.price * 2 > 5000',
                [['Bike', 15000], ['Tent', 3500]],
            ],
            'IN' => [
                'ON pr.productId IN (p.id, 99) AND p.id = 1',
                [['Bike', 15000], ['Bike', 1]],
            ],
            'only a literal' => [
                "ON pr.currency = 'EUR'",
                [['Bike', 50], ['Helmet', 50], ['Tent', 50], ['No price', 50]],
            ],
            'greater than' => [
                'ON p.id > pr.productId AND p.id < 3',
                [['Helmet', 15000]],
            ],
            'not equal' => [
                'ON p.id != pr.productId AND pr.productId != 99 AND p.id = 1',
                [['Bike', 1200], ['Bike', 50], ['Bike', 3500]],
            ],
            'OR at the top' => [
                "ON p.id = pr.productId OR pr.price < 10 AND p.id = 4",
                [['No price', 1]],
            ],
        ];
    }

    /**
     * @param list<array{string, int}> $expected
     */
    #[DataProvider('wholeConditions')]
    public function testOnTakesAWholeCondition(string $on, array $expected): void
    {
        $rows = $this->rows("SELECT p.name, pr.price FROM {P} AS p JOIN {L} AS pr $on");

        $this->assertSame(
            $expected,
            array_map(static fn (array $row): array => [$row['p.name'], $row['pr.price']], $rows)
        );
    }

    public function testLeftJoinKeepsALeftRowTheRestOfOnRejects(): void
    {
        $rows = $this->rows(
            "SELECT p.name, pr.price FROM {P} AS p LEFT JOIN {L} AS pr ON p.id = pr.productId AND pr.currency = 'EUR'"
        );

        $this->assertSame([
            ['p.name' => 'Bike', 'pr.price' => null],
            ['p.name' => 'Helmet', 'pr.price' => 50],
            ['p.name' => 'Tent', 'pr.price' => null],
            ['p.name' => 'No price', 'pr.price' => null],
        ], $rows);
    }

    public function testExplainNotesAJoinThatComparesEveryPair(): void
    {
        $notes = [];
        foreach (['ON p.id > pr.productId', 'ON pr.productId = p.id'] as $on) {
            foreach ($this->rows("EXPLAIN SELECT p.name FROM {P} AS p JOIN {L} AS pr $on") as $row) {
                if ($row['phase'] === 'join') {
                    $notes[] = $row['note'];
                }
            }
        }

        $this->assertStringEndsWith(', every pair of rows compared', $notes[0]);
        $this->assertStringContainsString('ON pr.productId = p.id (', $notes[1]);
        $this->assertStringNotContainsString('every pair', $notes[1]);
    }

    public function testSelectStarReturnsTheFromSourceOnce(): void
    {
        $rows = $this->rows('SELECT * FROM {P} AS p JOIN {L} AS pr ON p.id = pr.productId LIMIT 1');
        $this->assertSame([
            ['id' => 1, 'name' => 'Bike', 'category' => 'sport', 'pr' => $this->price(10, 1, 15000, 'CZK')],
        ], $rows);

        $rows = $this->rows('SELECT p.*, pr.price FROM {P} AS p JOIN {L} AS pr ON p.id = pr.productId LIMIT 1');
        $this->assertSame([['id' => 1, 'name' => 'Bike', 'category' => 'sport', 'pr.price' => 15000]], $rows);

        $rows = iterator_to_array($this->products()->limit(1)->execute()->fetchAll(), false);
        $this->assertSame([['id' => 1, 'name' => 'Bike', 'category' => 'sport']], $rows);
    }

    /**
     * @return array<string, array{string, class-string<\Throwable>, string}>
     */
    public static function aliasClashes(): array
    {
        return [
            'JOIN alias of FROM' => [
                'SELECT p.name FROM {P} AS p JOIN {L} AS p ON p.id = p.productId',
                AliasException::class,
                'Alias "p" is used by FROM and by a JOIN',
            ],
            'two JOINs' => [
                'SELECT p.name FROM {P} AS p JOIN {L} AS x ON p.id = x.productId JOIN {C} AS x ON x.code = p.category',
                AliasException::class,
                'Alias "x" is used by two JOINs',
            ],
            'JOIN alias is a field' => [
                'SELECT name FROM {P} AS p JOIN {L} AS category ON p.id = category.productId',
                JoinException::class,
                'JOIN alias "category" is also a field of the rows it joins to',
            ],
            'FROM alias is a field' => [
                'SELECT name FROM {P} AS name',
                AliasException::class,
                'FROM alias "name" is also a field of the source',
            ],
        ];
    }

    /**
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('aliasClashes')]
    public function testAliasClashesThrow(string $sql, string $class, string $message): void
    {
        $this->expectException($class);
        $this->expectExceptionMessage($message);
        $this->rows($sql);
    }

    public function testJoinWithoutOnThrows(): void
    {
        $query = $this->products()->innerJoin($this->pricelist(), 'pr');

        $this->expectException(JoinException::class);
        $this->expectExceptionMessage('JOIN AS pr has no ON condition');
        iterator_to_array($query->execute()->fetchAll());
    }

    public function testFluentOnTakesAWholeConditionAndAddsToIt(): void
    {
        $query = $this->products()
            ->select('p.name, pr.price')
            ->leftJoin($this->pricelist(), 'pr')
                ->on('pr.productId', Operator::EQUAL, 'p.id')
                ->on('pr.currency = "EUR" OR pr.price > 10000');

        $this->assertStringContainsString(
            'ON pr.productId = p.id AND (pr.currency = "EUR" OR pr.price > 10000)',
            (string) $query
        );
        $this->assertSame(
            [15000, 50, null, null],
            array_column(iterator_to_array($query->execute()->fetchAll(), false), 'pr.price')
        );
    }

    public function testFluentOnTakesAnExpressionKey(): void
    {
        $rows = iterator_to_array($this->products()
            ->select('p.name, c.title')
            ->innerJoin(Provider::fromFileQuery($this->source('C')), 'c')
                ->on('UPPER(c.code)', Operator::EQUAL, 'UPPER(p.category)')
            ->execute()
            ->fetchAll(), false);

        $this->assertSame(['Sport', 'Sport', 'Outdoor'], array_column($rows, 'c.title'));
    }

    public function testFluentOnWithSomeArgumentsThrows(): void
    {
        $this->expectException(JoinException::class);
        $this->expectExceptionMessage('ON takes either a whole condition, or a left key, an operator and a right key');
        $this->products()->innerJoin($this->pricelist(), 'pr')->on('p.id', Operator::EQUAL);
    }

    public function testFluentOnWithoutAJoinThrows(): void
    {
        $this->expectException(JoinException::class);
        $this->products()->on('a = b');
    }

    public function testBacktickedPathIsOneKeyAsInWhere(): void
    {
        $this->write('dotted.json', [['pr.productId' => 1, 'productId' => 2, 'v' => 'x']]);

        $rows = $this->rows('SELECT p.name FROM {P} AS p JOIN json({DIR}/dotted.json) AS pr ON p.id = `pr.productId`');

        // `pr.productId` is the key with a dot of the joined row, not pr's productId.
        $this->assertSame([['p.name' => 'Bike']], $rows);
    }

    public function testConditionIsPrintedAndParsesAgain(): void
    {
        $sql = "SELECT p.name, pr.price FROM {P} AS p LEFT JOIN {L} AS pr"
            . " ON pr.productId = p.id AND (pr.currency = 'CZK' OR pr.price < 100) WHERE p.id > 1";
        $query = Provider::fql($this->resolve($sql));

        $printed = (string) $query;
        $this->assertStringContainsString("ON pr.productId = p.id AND (pr.currency = 'CZK' OR pr.price < 100)", $printed);

        // The query string names the files without their directory.
        $cwd = (string) getcwd();
        chdir($this->dir);
        try {
            $reparsed = iterator_to_array(Provider::fql($printed)->execute()->fetchAll(), false);
        } finally {
            chdir($cwd);
        }
        $this->assertSame(iterator_to_array($query->execute()->fetchAll(), false), $reparsed);
        $this->assertCount(4, $reparsed);
    }

    public function testJoinedRowKeepsIntegerKeysOfTheLeftRow(): void
    {
        $left = Json::string((string) json_encode([[5 => 'five', 'id' => 1]]));
        $right = Json::string((string) json_encode([['id' => 1, 'v' => 'one']]));

        $rows = iterator_to_array($left->query()
            ->innerJoin($right->query(), 'r')->on('id', Operator::EQUAL, 'r.id')
            ->execute()
            ->fetchAll(), false);

        $this->assertSame([[5 => 'five', 'id' => 1, 'r' => ['id' => 1, 'v' => 'one']]], $rows);
    }

    /**
     * @return array<string, array{list<mixed>, ?string}>
     */
    public static function hashKeys(): array
    {
        return [
            'int' => [[1], 'n:1'],
            'numeric string' => [['1'], 'n:1'],
            'leading zero' => [['01'], 'n:1'],
            'integral float' => [[1.0], 'n:1'],
            'float' => [[1.5], 'n:1.5'],
            'decimal comma' => [['1,5'], 'n:1.5'],
            'string' => [['abc'], 's:abc'],
            'bool' => [[true], 'b:1'],
            'several' => [[1, 'abc'], '3|n:15|s:abc'],
            'null' => [[null], null],
            'empty string' => [[''], null],
            'one null of several' => [[1, null], null],
        ];
    }

    /**
     * @param list<mixed> $values
     */
    #[DataProvider('hashKeys')]
    public function testHashKeyMatchesValuesAsEqualityDoes(array $values, ?string $expected): void
    {
        $this->assertSame($expected, JoinCondition::hashKey($values));
    }

    /**
     * @param array<int|string, mixed> $rows
     */
    private function write(string $name, array $rows): void
    {
        file_put_contents($this->dir . '/' . $name, json_encode($rows));
    }

    /**
     * @return list<array<int|string, mixed>>
     */
    private function rows(string $sql): array
    {
        return iterator_to_array(Provider::fql($this->resolve($sql))->execute()->fetchAll(), false);
    }

    private function resolve(string $sql): string
    {
        return strtr($sql, [
            '{P}' => $this->source('P'),
            '{L}' => $this->source('L'),
            '{C}' => $this->source('C'),
            '{DIR}' => $this->dir,
        ]);
    }

    private function source(string $name): string
    {
        return match ($name) {
            'P' => sprintf('json(%s/products.json)', $this->dir),
            'L' => sprintf('json(%s/pricelist.json)', $this->dir),
            'C' => sprintf('json(%s/categories.json)', $this->dir),
        };
    }

    private function products(): \FQL\Interface\Query
    {
        return Provider::fromFileQuery($this->source('P'))->from('*')->as('p');
    }

    private function pricelist(): \FQL\Interface\Query
    {
        return Provider::fromFileQuery($this->source('L'));
    }

    /**
     * @return array{id: int, productId: int, price: int, currency: string}
     */
    private function price(int $id, int $productId, int $price, string $currency): array
    {
        return ['id' => $id, 'productId' => $productId, 'price' => $price, 'currency' => $currency];
    }
}
