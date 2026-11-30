<?php

namespace SQL;

use FQL\Exception\AliasException;
use FQL\Exception\SelectException;
use FQL\Query\Provider;
use FQL\Sql\Compiler;
use FQL\Sql\Printer\FqlPrinter;
use FQL\Sql\Provider as SqlProvider;
use PHPUnit\Framework\TestCase;

/**
 * An unquoted dot in a SELECT alias nests the value in the result row; a trailing
 * `[]` makes it a list; backticks keep the alias a literal key.
 */
class SqlAliasPathTest extends TestCase
{
    private string $basePath;
    private string $source;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/fiquela-alias-path-' . uniqid();
        mkdir($this->basePath, 0775, true);
        file_put_contents(
            $this->basePath . '/products.csv',
            implode("\n", [
                'code;pairCode;name;variant:Rozmer uteráku;stock:Horný sklad;variantVisibility',
                '386729;1;Velúrový uterák JESSI;30x50cm;5;1',
                '386730;1;Velúrový uterák JESSI;50x90cm;12;1',
                '386731;1;Velúrový uterák JESSI;70x140cm;0;0',
                '400001;2;Osuška v striebornej farbe;70x140cm;3;1',
            ]) . "\n"
        );
        $this->source = sprintf('csv(%s/products.csv, delimiter: ";")', $this->basePath);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->basePath . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->basePath);
    }

    public function testCollectObjectIntoXmlWritesWrapperAndRepeatedElements(): void
    {
        $target = $this->basePath . '/out.xml';
        $query = Provider::fql(sprintf(
            'SELECT
                name,
                SUM(`stock:Horný sklad`) AS stockAmount,
                COLLECT_OBJECT(
                    code,
                    CONCAT(name, ": ", `variant:Rozmer uteráku`) AS variantName,
                    `stock:Horný sklad` AS stock
                    ORDER BY `stock:Horný sklad` DESC
                ) AS VARIANTS.VARIANT[]
            FROM %s
            GROUP BY pairCode
            ORDER BY stockAmount DESC
            INTO xml(%s).SHOP.ITEM',
            $this->source,
            $target
        ));
        $into = $query->getInto();
        $this->assertNotNull($into);
        $query->execute()->into($into);

        $xml = (string) preg_replace('/>\s+</', '><', (string) file_get_contents($target));
        $this->assertStringContainsString(
            '<ITEM><name>Velúrový uterák JESSI</name><stockAmount>17</stockAmount><VARIANTS>'
            . '<VARIANT><code>386730</code><variantName>Velúrový uterák JESSI: 50x90cm</variantName>'
            . '<stock>12</stock></VARIANT>'
            . '<VARIANT><code>386729</code><variantName>Velúrový uterák JESSI: 30x50cm</variantName>'
            . '<stock>5</stock></VARIANT>'
            . '<VARIANT><code>386731</code><variantName>Velúrový uterák JESSI: 70x140cm</variantName>'
            . '<stock>0</stock></VARIANT>'
            . '</VARIANTS></ITEM>'
            . '<ITEM><name>Osuška v striebornej farbe</name><stockAmount>3</stockAmount><VARIANTS>'
            . '<VARIANT><code>400001</code><variantName>Osuška v striebornej farbe: 70x140cm</variantName>'
            . '<stock>3</stock></VARIANT>'
            . '</VARIANTS></ITEM>',
            $xml
        );
    }

    public function testCollectObjectIntoJsonNestsTheList(): void
    {
        $target = $this->basePath . '/out.json';
        $query = Provider::fql(sprintf(
            'SELECT pairCode, COLLECT_OBJECT(code) AS VARIANTS.VARIANT[] FROM %s GROUP BY pairCode INTO json(%s).items',
            $this->source,
            $target
        ));
        $into = $query->getInto();
        $this->assertNotNull($into);
        $query->execute()->into($into);

        $decoded = json_decode((string) file_get_contents($target), true);
        $this->assertSame(
            [
                ['pairCode' => '1', 'VARIANTS' => ['VARIANT' => [
                    ['code' => '386729'],
                    ['code' => '386730'],
                    ['code' => '386731'],
                ]]],
                ['pairCode' => '2', 'VARIANTS' => ['VARIANT' => [['code' => '400001']]]],
            ],
            $decoded['items'] ?? null
        );
    }

    public function testPathAliasesNestAndKeepColumnOrder(): void
    {
        $rows = $this->rows(
            'SELECT code AS product.code, name, `variant:Rozmer uteráku` AS product.size FROM %s LIMIT 1'
        );

        $this->assertSame(
            [['product' => ['code' => '386729', 'size' => '30x50cm'], 'name' => 'Velúrový uterák JESSI']],
            $rows
        );
    }

    public function testBacktickedAliasStaysALiteralKey(): void
    {
        $rows = $this->rows(
            'SELECT name AS `a.b`, COUNT(*) AS `c.d`, MAX(code) AS `tags[]` FROM %s GROUP BY pairCode LIMIT 1'
        );

        $this->assertSame([['a.b' => 'Velúrový uterák JESSI', 'c.d' => 3, 'tags[]' => 386731]], $rows);
    }

    public function testBacktickedSegmentInsideAPath(): void
    {
        $rows = $this->rows('SELECT name AS `a.b`.c FROM %s LIMIT 1');

        $this->assertSame([['a.b' => ['c' => 'Velúrový uterák JESSI']]], $rows);
    }

    public function testListSuffixWrapsScalarsAndNull(): void
    {
        $rows = $this->rows('SELECT code AS tags[], missing AS none[] FROM %s LIMIT 1');

        $this->assertSame([['tags' => ['386729'], 'none' => []]], $rows);
    }

    public function testOverlappingAliasesThrow(): void
    {
        $this->expectException(AliasException::class);
        $this->expectExceptionMessage('"a" and "a.b" overlap in the result row');

        $this->rows('SELECT name AS a, code AS a.b FROM %s');
    }

    public function testPathRunningIntoASourceColumnThrows(): void
    {
        $this->expectException(SelectException::class);
        $this->expectExceptionMessage('Alias "name.x" overlaps another field in the result row');

        $this->rows('SELECT *, code AS name.x FROM %s LIMIT 1');
    }

    public function testInvalidAliasPathThrows(): void
    {
        $this->expectException(AliasException::class);
        $this->expectExceptionMessage('Invalid alias "a[].b": [] is allowed only at the end');

        $this->rows('SELECT code AS a[].b FROM %s');
    }

    public function testFluentAliasPath(): void
    {
        $rows = iterator_to_array(
            Provider::fromFileQuery($this->source)
                ->select('code')->as('product.codes[]')
                ->select('name')->as('product.name')
                ->select('pairCode')->as('`pair.code`')
                ->limit(1)
                ->execute()
                ->fetchAll(),
            false
        );

        $this->assertSame(
            [['product' => ['codes' => ['386729'], 'name' => 'Velúrový uterák JESSI'], 'pair.code' => '1']],
            $rows
        );
    }

    public function testHavingOrderByDistinctAndExcludeWorkOnTheFlatRow(): void
    {
        $grouped = $this->rows(
            'SELECT pairCode, SUM(`stock:Horný sklad`) AS total, COLLECT_OBJECT(code) AS v.codes[]
            FROM %s GROUP BY pairCode HAVING total > 4 ORDER BY total DESC'
        );
        $this->assertSame('1', $grouped[0]['pairCode'] ?? null);
        $this->assertCount(1, $grouped);
        $this->assertCount(3, $grouped[0]['v']['codes'] ?? []);

        $distinct = $this->rows('SELECT DISTINCT pairCode AS pair.code FROM %s ORDER BY pair.code DESC');
        $this->assertSame([['pair' => ['code' => '2']], ['pair' => ['code' => '1']]], $distinct);

        $excluded = $this->rows('SELECT code AS a.b, name EXCLUDE name FROM %s LIMIT 1');
        $this->assertSame([['a' => ['b' => '386729']]], $excluded);
    }

    public function testCollectObjectInnerPathAliasWritesAttributes(): void
    {
        $target = $this->basePath . '/attributes.xml';
        $query = Provider::fql(sprintf(
            'SELECT pairCode AS @attributes.id,
                COLLECT_OBJECT(code AS @attributes.code, `variant:Rozmer uteráku` AS size) AS VARIANTS.VARIANT[]
            FROM %s WHERE pairCode = "2" GROUP BY pairCode INTO xml(%s).SHOP.ITEM',
            $this->source,
            $target
        ));
        $into = $query->getInto();
        $this->assertNotNull($into);
        $query->execute()->into($into);

        $xml = (string) preg_replace('/>\s+</', '><', (string) file_get_contents($target));
        $this->assertStringContainsString(
            '<ITEM id="2"><VARIANTS><VARIANT code="400001"><size>70x140cm</size></VARIANT></VARIANTS></ITEM>',
            $xml
        );
    }

    public function testUnionRowsAreNestedOnce(): void
    {
        $rows = $this->rows(sprintf(
            'SELECT code AS p.code FROM %%s WHERE pairCode = "2"
            UNION ALL
            SELECT code AS p.code FROM %s WHERE code = "386729"',
            $this->source
        ));

        $this->assertSame([['p' => ['code' => '400001']], ['p' => ['code' => '386729']]], $rows);
    }

    public function testPrinterAndFormatterKeepLiteralBackticks(): void
    {
        $sql = 'SELECT name AS `a.b`, code AS x.y[], COLLECT_OBJECT(code AS `k.l`) AS `V`.I[] FROM json(a.json)';

        $this->assertSame($sql, (new FqlPrinter())->print((new Compiler($sql))->toAst()));
        $this->assertStringContainsString('name AS `a.b`', SqlProvider::format($sql));
        $this->assertStringContainsString('code AS x.y[]', SqlProvider::format($sql));
    }

    /**
     * @return list<array<int|string, mixed>>
     */
    private function rows(string $sql): array
    {
        /** @var list<array<int|string, mixed>> $rows */
        $rows = iterator_to_array(
            Provider::fql(sprintf($sql, $this->source))->execute()->fetchAll(),
            false
        );
        return $rows;
    }
}
