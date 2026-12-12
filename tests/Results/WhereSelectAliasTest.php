<?php

namespace Results;

use FQL\Enum\Operator;
use FQL\Exception\QueryLogicException;
use FQL\Interface\Query;
use FQL\Query\Provider as QueryProvider;
use FQL\Sql\Provider;
use PHPUnit\Framework\TestCase;

/**
 * WHERE runs before SELECT and cannot read a SELECT alias, as in SQL. A bare name in
 * WHERE that is a SELECT alias reads the field of the row with that name; a row without
 * such a field throws instead of reading null, which silently matched nothing.
 */
class WhereSelectAliasTest extends TestCase
{
    private const JSON = '{"data":['
        . '{"id":1,"brand":"Lelit","price":5,"info":{"price":1}},'
        . '{"id":2,"brand":"Hario","price":7},'
        . '{"id":3,"brand":"Hario","price":2},'
        . '{"id":4,"brand":"Bialetti","price":9}'
        . ']}';

    /** The first row has the field "b" (null), the second has not. */
    private const JSON_PARTLY = '{"data":[{"id":1,"brand":"Lelit","b":null},{"id":2,"brand":"Hario"}]}';

    private const CSV = "id,brand,price\n1,Lelit,5\n2,Hario,7\n3,Hario,2\n4,Bialetti,9\n";

    private const ALIAS_ERROR = 'WHERE cannot use "%s": it is a SELECT alias, and WHERE runs before SELECT; '
        . 'repeat its expression in WHERE, or filter by the alias in HAVING';

    private const AGGREGATE_ERROR = 'WHERE cannot use "%s": it is the alias of an aggregate function, '
        . 'which is computed after WHERE; filter by it in HAVING';

    private static string $json;
    private static string $partly;
    private static string $csv;

    public static function setUpBeforeClass(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'fql-where-alias-');
        @unlink($base);
        self::$json = $base . '.json';
        self::$partly = $base . '-partly.json';
        self::$csv = $base . '.csv';
        file_put_contents(self::$json, self::JSON);
        file_put_contents(self::$partly, self::JSON_PARTLY);
        file_put_contents(self::$csv, self::CSV);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$json);
        @unlink(self::$partly);
        @unlink(self::$csv);
    }

    /**
     * @return list<array<int|string, mixed>>
     */
    private function fql(string $sql): array
    {
        $sql = str_replace(
            ['{f}', '{partly}', '{csv}'],
            ['json(' . self::$json . ').data', 'json(' . self::$partly . ').data', 'csv(' . self::$csv . ')'],
            $sql
        );
        return iterator_to_array(Provider::compile($sql)->toQuery()->execute()->fetchAll(), false);
    }

    private function fluent(): Query
    {
        return QueryProvider::fromFileQuery('json(' . self::$json . ').data');
    }

    /**
     * @return list<array<int|string, mixed>>
     */
    private function rows(Query $query): array
    {
        return iterator_to_array($query->execute()->fetchAll(), false);
    }

    private function aliasError(string $sql): QueryLogicException
    {
        try {
            $this->fql($sql);
        } catch (QueryLogicException $e) {
            return $e;
        }
        $this->fail('Expected QueryLogicException for: ' . $sql);
    }

    public function testAliasOfAFunctionIsAnError(): void
    {
        $sql = 'SELECT id, LOWER(brand) AS b FROM {f} WHERE b = "lelit"';
        $this->assertSame(sprintf(self::ALIAS_ERROR, 'b'), $this->aliasError($sql)->getMessage());
        // The expression itself, as the message says.
        $this->assertSame(
            [['id' => 1, 'b' => 'lelit']],
            $this->fql('SELECT id, LOWER(brand) AS b FROM {f} WHERE LOWER(brand) = "lelit"')
        );
    }

    public function testAliasOfAnExpressionOrAColumnIsAnError(): void
    {
        $this->assertSame(
            sprintf(self::ALIAS_ERROR, 'dbl'),
            $this->aliasError('SELECT id, price * 2 AS dbl FROM {f} WHERE dbl >= 10')->getMessage()
        );
        $this->assertSame(
            sprintf(self::ALIAS_ERROR, 'maker'),
            $this->aliasError('SELECT brand AS maker FROM {f} WHERE maker = "Hario"')->getMessage()
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function aliasPlaces(): array
    {
        return [
            'backticks' => ['WHERE `b` = "lelit"'],
            'in a function' => ['WHERE UPPER(b) = "LELIT"'],
            'in a list' => ['WHERE b IN ("lelit", "bialetti")'],
            'on the right' => ['WHERE "bialetti" = b'],
            'in parentheses' => ['WHERE (id > 0 AND (b = "lelit" OR price > 6))'],
            'after OR' => ['WHERE id = 1 OR b = "hario"'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('aliasPlaces')]
    public function testAliasAnywhereInWhereIsAnError(string $where): void
    {
        $this->assertStringStartsWith(
            'WHERE cannot use "b"',
            $this->aliasError('SELECT id, LOWER(brand) AS b FROM {f} ' . $where)->getMessage()
        );
    }

    public function testAliasInASchemaSourceIsAnError(): void
    {
        $this->assertStringStartsWith(
            'WHERE cannot use "b"',
            $this->aliasError('SELECT id, LOWER(brand) AS b FROM {csv} WHERE b = "lelit"')->getMessage()
        );
    }

    public function testASourceColumnOfTheSameNameIsRead(): void
    {
        $this->assertSame(
            [['id' => 1, 'brand' => 'lelit']],
            $this->fql('SELECT id, LOWER(brand) AS brand FROM {f} WHERE brand = "Lelit"')
        );
        $this->assertSame([], $this->fql('SELECT id, LOWER(brand) AS brand FROM {f} WHERE brand = "lelit"'));
        $this->assertSame(
            [['id' => '1', 'brand' => 'lelit']],
            $this->fql('SELECT id, LOWER(brand) AS brand FROM {csv} WHERE brand = "Lelit"')
        );
    }

    public function testEachRowOfASourceWithoutSchemaDecides(): void
    {
        // The first row has the field "b" (null) and matches; LIMIT stops before the second.
        $this->assertSame(
            [['id' => 1, 'b' => 'lelit']],
            $this->fql('SELECT id, LOWER(brand) AS b FROM {partly} WHERE b IS NULL LIMIT 1')
        );
        // The second row has no such field.
        $this->assertStringStartsWith(
            'WHERE cannot use "b"',
            $this->aliasError('SELECT id, LOWER(brand) AS b FROM {partly} WHERE b IS NULL')->getMessage()
        );
    }

    public function testHavingReadsTheAlias(): void
    {
        $this->assertSame(
            [['id' => 1, 'b' => 'lelit']],
            $this->fql('SELECT id, LOWER(brand) AS b FROM {f} HAVING b = "lelit"')
        );
        $this->assertSame(
            [['b' => 'hario', 'n' => 2]],
            $this->fql('SELECT LOWER(brand) AS b, COUNT(*) AS n FROM {f} WHERE price > 0 GROUP BY b HAVING b = "hario"')
        );
    }

    public function testTheAliasOfAnAggregateIsAnError(): void
    {
        $this->assertSame(
            sprintf(self::AGGREGATE_ERROR, 'cnt'),
            $this->aliasError('SELECT brand, COUNT(*) AS cnt FROM {f} WHERE cnt > 1 GROUP BY brand')->getMessage()
        );
        $this->assertSame(
            sprintf(self::AGGREGATE_ERROR, 'avgp'),
            $this->aliasError(
                'SELECT brand, ROUND(AVG(price), 1) AS avgp FROM {f} WHERE (id > 0 AND avgp > 1) GROUP BY brand'
            )->getMessage()
        );
    }

    public function testTheAliasOfAnAggregateNamedAsASourceColumnReadsTheColumn(): void
    {
        $rows = $this->fql('SELECT brand, SUM(price) AS price FROM {f} WHERE price > 4 GROUP BY brand ORDER BY brand');
        $this->assertSame(
            [['brand' => 'Bialetti', 'price' => 9], ['brand' => 'Hario', 'price' => 7], ['brand' => 'Lelit', 'price' => 5]],
            $rows
        );
    }

    public function testNestedAliasReadsThePathAsBefore(): void
    {
        // `info.price` is a path of the source, not the alias.
        $this->assertSame(
            [['id' => 1, 'info' => ['price' => 5]]],
            $this->fql('SELECT id, price AS info.price FROM {f} WHERE info.price = 1')
        );
        $this->assertSame([], $this->fql('SELECT id, brand AS meta.b FROM {f} WHERE meta.b = "Lelit"'));
    }

    public function testFluentWhereOnAnAliasIsAnError(): void
    {
        $query = $this->fluent()->select('id')->select('LOWER(brand)')->as('b')->where('b', Operator::EQUAL, 'lelit');
        $this->expectException(QueryLogicException::class);
        $this->expectExceptionMessage(sprintf(self::ALIAS_ERROR, 'b'));
        $this->rows($query);
    }

    public function testFluentWhereOnAnAliasInAnExpressionIsAnError(): void
    {
        $query = $this->fluent()->select('id')->select('LOWER(brand)')->as('b')->where('UPPER(b)', Operator::EQUAL, 'X');
        $this->expectException(QueryLogicException::class);
        $this->expectExceptionMessage('WHERE cannot use "b"');
        $this->rows($query);
    }

    public function testFluentWhereOnTheAliasOfAnAggregateInAGroupIsAnError(): void
    {
        $query = $this->fluent()
            ->select('brand')->count('id')->as('cnt')
            ->whereGroup()->where('cnt', Operator::GREATER_THAN, 1)->endGroup()
            ->groupBy('brand');
        $this->expectException(QueryLogicException::class);
        $this->expectExceptionMessage(sprintf(self::AGGREGATE_ERROR, 'cnt'));
        $this->rows($query);
    }

    public function testFluentValueIsNotAnAlias(): void
    {
        // The value of a fluent condition is the literal when the row has no such field.
        $query = $this->fluent()->select('id')->select('LOWER(brand)')->as('b')->where('brand', Operator::EQUAL, 'b');
        $this->assertSame([], $this->rows($query));
    }

    public function testWhereWithoutAnAliasIsUnchanged(): void
    {
        $this->assertSame(
            [['id' => 2, 'b' => 'hario'], ['id' => 4, 'b' => 'bialetti']],
            $this->fql('SELECT id, LOWER(brand) AS b FROM {f} WHERE price > 6')
        );
    }
}
