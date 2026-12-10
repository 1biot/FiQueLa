<?php

namespace SQL;

use FQL\Exception\QueryLogicException;
use FQL\Sql\Lint\LintIssue;
use FQL\Sql\Parser\ParseException;
use FQL\Sql\Provider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Queries that used to return a plausible but wrong result without an error: a
 * repeated clause replaced the first one, text after the end of the query and
 * clauses after DESCRIBE were ignored, GROUP BY by a SELECT alias grouped every
 * row into one group, and AND after OR does not bind tighter as in SQL.
 */
class SilentClausesTest extends TestCase
{
    private const DATA = '{"data":['
        . '{"id":1,"name":"Alpha","cat":"A","price":300},'
        . '{"id":2,"name":"Beta","cat":"a","price":100},'
        . '{"id":3,"name":"Gamma","cat":"B","price":500},'
        . '{"id":4,"name":"Delta","cat":"b","price":200},'
        . '{"id":5,"name":"Epsilon","cat":"b","price":50}'
        . ']}';

    private static string $file;

    public static function setUpBeforeClass(): void
    {
        self::$file = tempnam(sys_get_temp_dir(), 'fql-silent-') . '.json';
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

    private function parseError(string $sql): ParseException
    {
        try {
            Provider::compile(str_replace('{f}', 'json(a.json).data', $sql))->toAst();
        } catch (ParseException $e) {
            return $e;
        }
        $this->fail('Expected a parse error for: ' . $sql);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function duplicateClauses(): array
    {
        return [
            'from' => ['SELECT id FROM {f} FROM {f}', 'FROM', 'FROM'],
            'where' => ['SELECT id FROM {f} WHERE id = 1 WHERE id = 2', 'WHERE', 'WHERE'],
            'group by' => ['SELECT cat FROM {f} GROUP BY cat GROUP BY id', 'GROUP BY', 'GROUP'],
            'having' => ['SELECT cat, COUNT(*) AS c FROM {f} GROUP BY cat HAVING c > 1 HAVING c < 5', 'HAVING', 'HAVING'],
            'order by' => ['SELECT id FROM {f} ORDER BY id ORDER BY name', 'ORDER BY', 'ORDER'],
            'limit' => ['SELECT id FROM {f} LIMIT 1 LIMIT 2', 'LIMIT', 'LIMIT'],
            'offset' => ['SELECT id FROM {f} LIMIT 1 OFFSET 1 OFFSET 2', 'OFFSET', 'OFFSET'],
            'offset in limit' => ['SELECT id FROM {f} OFFSET 1 LIMIT 2, 3', 'OFFSET', 'LIMIT'],
            'into' => ['SELECT id FROM {f} INTO csv(a.csv) INTO csv(b.csv)', 'INTO', 'INTO'],
            'apart' => ['SELECT id FROM {f} WHERE id = 1 ORDER BY id WHERE id = 2', 'WHERE', 'WHERE'],
        ];
    }

    #[DataProvider('duplicateClauses')]
    public function testARepeatedClauseIsAParseError(string $sql, string $clause, string $keyword): void
    {
        $e = $this->parseError($sql);
        $this->assertSame('duplicate-clause', $e->getParams()['kind']);
        $this->assertSame($clause, $e->getParams()['clause']);
        $this->assertSame($keyword, $e->token->raw);
        $this->assertStringStartsWith(sprintf('Duplicate %s clause: a query has only one', $clause), $e->getReason());
        // The span is the second keyword, not the first one.
        $sql = str_replace('{f}', 'json(a.json).data', $sql);
        $this->assertSame(strrpos($sql, $keyword), $e->getSpan()?->start);
    }

    public function testTheConditionsHint(): void
    {
        $this->assertSame(
            'Duplicate WHERE clause: a query has only one (join the conditions with AND or OR)',
            $this->parseError('SELECT id FROM {f} WHERE id = 1 WHERE id = 2')->getReason()
        );
    }

    public function testLimitAndOffsetStillCombine(): void
    {
        $this->assertSame([3, 4], array_column($this->fql('SELECT id FROM {f} LIMIT 2 OFFSET 2'), 'id'));
        $this->assertSame([3, 4], array_column($this->fql('SELECT id FROM {f} OFFSET 2 LIMIT 2'), 'id'));
        $this->assertSame([2, 3], array_column($this->fql('SELECT id FROM {f} LIMIT 2 ORDER BY id OFFSET 1'), 'id'));
    }

    public function testRepeatedClausesInASubqueryAndAUnionAreTheirOwn(): void
    {
        $rows = $this->fql('SELECT id FROM {f} WHERE id = 1 UNION ALL SELECT id FROM {f} WHERE id = 2');
        $this->assertSame([1, 2], array_column($rows, 'id'));
        $this->assertSame(
            'WHERE',
            $this->parseError('SELECT id FROM {f} UNION SELECT id FROM {f} WHERE id = 1 WHERE id = 2')->getParams()['clause']
        );
    }

    public function testTextAfterTheEndOfTheQueryIsAParseError(): void
    {
        $e = $this->parseError('SELECT id FROM {f} LIMIT 1 )');
        $this->assertSame(')', $e->token->raw);
        $this->assertSame('statement (after the end of the query)', $e->getParams()['context']);
    }

    public function testDescribeTakesOnlyASource(): void
    {
        foreach (['DESCRIBE {f} LIMIT 2', 'DESCRIBE {f} WHERE id = 1', 'DESCRIBE {f} ORDER BY id'] as $sql) {
            $e = $this->parseError($sql);
            $this->assertSame('unsupported-syntax', $e->getParams()['kind'], $sql);
            $this->assertStringStartsWith('DESCRIBE takes only a source', $e->getReason());
        }
        $this->assertNotEmpty($this->fql('DESCRIBE {f}'));
    }

    public function testGroupByASelectAlias(): void
    {
        $rows = $this->fql('SELECT LOWER(cat) AS c, COUNT(*) AS n FROM {f} GROUP BY c ORDER BY c');
        $this->assertSame([['c' => 'a', 'n' => 2], ['c' => 'b', 'n' => 3]], $rows);
        // The same as grouping by the expression itself.
        $this->assertSame($rows, $this->fql('SELECT LOWER(cat) AS c, COUNT(*) AS n FROM {f} GROUP BY LOWER(cat) ORDER BY c'));
        // In backticks, next to a column, and as an alias of a plain column.
        $this->assertSame($rows, $this->fql('SELECT LOWER(cat) AS c, COUNT(*) AS n FROM {f} GROUP BY `c` ORDER BY c'));
        $this->assertCount(4, $this->fql('SELECT cat AS k, COUNT(*) AS n FROM {f} GROUP BY k'));
        $this->assertCount(5, $this->fql('SELECT LOWER(cat) AS c, id, COUNT(*) AS n FROM {f} GROUP BY c, id'));
    }

    public function testAnAliasWinsOverASourceColumnOfTheSameName(): void
    {
        $rows = $this->fql('SELECT LOWER(cat) AS cat, COUNT(*) AS n FROM {f} GROUP BY cat ORDER BY cat');
        $this->assertSame([['cat' => 'a', 'n' => 2], ['cat' => 'b', 'n' => 3]], $rows);
    }

    public function testGroupByAnAliasThroughTheFluentApi(): void
    {
        $rows = iterator_to_array(
            \FQL\Query\Provider::fromFileQuery('json(' . self::$file . ').data')
                ->select('LOWER(cat)')->as('c')
                ->count('id')->as('n')
                ->groupBy('c')
                ->execute()
                ->fetchAll(),
            false
        );
        $this->assertCount(2, $rows);
    }

    public function testGroupByTheAliasOfAnAggregateIsAnError(): void
    {
        $this->expectException(QueryLogicException::class);
        $this->expectExceptionMessage('GROUP BY cannot use "n": it is the alias of an aggregate function');
        $this->fql('SELECT cat, COUNT(*) AS n FROM {f} GROUP BY n');
    }

    /**
     * @return array<string, array{string, list<array{string, string, string}>}>
     */
    public static function mixedConditions(): array
    {
        return [
            'and after or' => ['WHERE a = 1 OR b = 2 AND c = 3', [['AND', 'OR', 'a = 1 OR b = 2 AND c = 3']]],
            'xor after or' => ['WHERE a = 1 OR b = 2 XOR c = 3', [['XOR', 'OR', 'a = 1 OR b = 2 XOR c = 3']]],
            'and after xor' => ['WHERE a = 1 XOR b = 2 AND c = 3', [['AND', 'XOR', 'a = 1 XOR b = 2 AND c = 3']]],
            'and after and, or' => ['WHERE a = 1 AND b = 2 OR c = 3 AND d = 4', [['AND', 'OR', 'a = 1 AND b = 2 OR c = 3 AND d = 4']]],
            'nested group' => ['WHERE x = 0 AND (a = 1 OR b = 2 AND c = 3)', [['AND', 'OR', 'a = 1 OR b = 2 AND c = 3']]],
            'having' => ['GROUP BY a HAVING a = 1 OR a = 2 AND a = 3', [['AND', 'OR', 'a = 1 OR a = 2 AND a = 3']]],
            'and before or' => ['WHERE a = 1 AND b = 2 OR c = 3', []],
            'one operator' => ['WHERE a = 1 OR b = 2 OR c = 3', []],
            'parentheses' => ['WHERE a = 1 OR (b = 2 AND c = 3)', []],
            'or group then and' => ['WHERE (a = 1 OR b = 2) AND c = 3', []],
        ];
    }

    /**
     * @param list<array{string, string, string}> $expected
     */
    #[DataProvider('mixedConditions')]
    public function testAndAfterOrIsAWarning(string $tail, array $expected): void
    {
        $sql = 'SELECT a FROM json(a.json) ' . $tail;
        $issues = array_values(array_filter(
            Provider::lint($sql)->issues,
            static fn (LintIssue $i): bool => $i->rule === 'mixed-and-or'
        ));
        $this->assertSame(
            $expected,
            array_map(
                static fn (LintIssue $i): array => [$i->params['operator'], $i->params['after'], (string) $i->span?->slice($sql)],
                $issues
            )
        );
        foreach ($issues as $issue) {
            $this->assertSame('warning', $issue->severity->value);
        }
    }
}
