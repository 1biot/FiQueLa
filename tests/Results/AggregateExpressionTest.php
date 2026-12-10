<?php

namespace Results;

use FQL\Exception\QueryLogicException;
use FQL\Sql\Provider;
use PHPUnit\Framework\TestCase;

/**
 * An aggregate may be written inside an expression – in SELECT, HAVING and ORDER BY –
 * without an alias of its own: the grouping phase computes it under a hidden key of
 * the group's row, which never reaches the result.
 */
class AggregateExpressionTest extends TestCase
{
    private const DATA = '{"data":['
        . '{"id":1,"cat":"a","price":300},'
        . '{"id":2,"cat":"b","price":100},'
        . '{"id":3,"cat":"a","price":500},'
        . '{"id":4,"cat":"b","price":200},'
        . '{"id":5,"cat":"b","price":50},'
        . '{"id":6,"cat":"c","price":1000}'
        . ']}';

    private static string $file;

    public static function setUpBeforeClass(): void
    {
        self::$file = tempnam(sys_get_temp_dir(), 'fql-aggregate-') . '.json';
        file_put_contents(self::$file, self::DATA);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$file);
    }

    /**
     * @return list<array<int|string, mixed>>
     */
    private function fql(string $sql): array
    {
        $sql = str_replace('{f}', 'json(' . self::$file . ').data', $sql);
        return iterator_to_array(Provider::compile($sql)->toQuery()->execute()->fetchAll(), false);
    }

    public function testHavingWithAnAggregateWithoutAnAlias(): void
    {
        $this->assertSame(
            [['cat' => 'a', 'COUNT(*)' => 2], ['cat' => 'b', 'COUNT(*)' => 3]],
            $this->fql('SELECT cat, COUNT(*) FROM {f} GROUP BY cat HAVING COUNT(*) > 1')
        );
    }

    public function testHavingWithAnAggregateTheSelectDoesNotHave(): void
    {
        $this->assertSame(
            [['cat' => 'a'], ['cat' => 'c']],
            $this->fql('SELECT cat FROM {f} GROUP BY cat HAVING SUM(price) > 500')
        );
        $this->assertSame(
            [['cat' => 'b']],
            $this->fql('SELECT cat FROM {f} GROUP BY cat HAVING count(*) > 2 AND MIN(price) < 100')
        );
        $this->assertSame(
            [['cat' => 'b']],
            $this->fql('SELECT cat FROM {f} GROUP BY cat HAVING COUNT(DISTINCT price) = 3')
        );
    }

    public function testOrderByAnAggregate(): void
    {
        $this->assertSame(
            ['c', 'a', 'b'],
            array_column($this->fql('SELECT cat FROM {f} GROUP BY cat ORDER BY MAX(price) DESC'), 'cat')
        );
        // A bounded sort (ORDER BY … LIMIT) and an aggregate the SELECT has without an alias.
        $this->assertSame(
            [['cat' => 'b', 'COUNT(*)' => 3]],
            $this->fql('SELECT cat, COUNT(*) FROM {f} GROUP BY cat ORDER BY COUNT(*) DESC LIMIT 1')
        );
        $this->assertSame(
            ['b', 'a', 'c'],
            array_column($this->fql('SELECT cat FROM {f} GROUP BY cat ORDER BY SUM(price) / COUNT(*)'), 'cat')
        );
    }

    public function testAnAggregateInsideASelectExpression(): void
    {
        $this->assertSame(
            [['cat' => 'a', 'avg' => 400.0], ['cat' => 'b', 'avg' => 116.67], ['cat' => 'c', 'avg' => 1000.0]],
            $this->fql('SELECT cat, ROUND(AVG(price), 2) AS avg FROM {f} GROUP BY cat')
        );
        $this->assertSame(
            ['a' => 400, 'b' => 116, 'c' => 1000],
            array_map(
                'intval',
                array_column($this->fql('SELECT cat, SUM(price) / COUNT(*) AS avg FROM {f} GROUP BY cat'), 'avg', 'cat')
            )
        );
        $this->assertSame(
            [['size' => 'one'], ['size' => 'many'], ['size' => 'many']],
            $this->fql(
                'SELECT CASE WHEN COUNT(*) > 1 THEN "many" ELSE "one" END AS size FROM {f} GROUP BY cat ORDER BY size DESC'
            )
        );
    }

    public function testAnAggregateExpressionWithoutGroupByIsOneGroup(): void
    {
        $this->assertSame([['total' => 2150, 'avg' => 358.33]], $this->fql(
            'SELECT SUM(price) AS total, ROUND(AVG(price), 2) AS avg FROM {f}'
        ));
    }

    public function testHiddenAggregatesStayOutOfTheResult(): void
    {
        $rows = $this->fql('SELECT * FROM {f} GROUP BY cat HAVING COUNT(*) > 1 ORDER BY MAX(price)');
        $this->assertSame([['id' => 2, 'cat' => 'b', 'price' => 100], ['id' => 1, 'cat' => 'a', 'price' => 300]], $rows);
    }

    public function testAnAggregateInWhereIsStillAnError(): void
    {
        $this->expectException(QueryLogicException::class);
        $this->expectExceptionMessage('Aggregate function COUNT cannot be evaluated row-by-row');
        $this->fql('SELECT cat FROM {f} WHERE COUNT(*) > 1');
    }
}
