<?php

namespace Results;

use FQL\Query\FileQuery;
use FQL\Results\InMemory;
use FQL\Sql\Provider;
use FQL\Stream\Ods;
use FQL\Stream\Xls;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PHPUnit\Framework\TestCase;

/**
 * Columns with integer keys – a CSV read with `useHeader: "0"` – are written by
 * into() under their keys as text ("0", "1", …), next to any string keys.
 */
class IntoNumericKeysTest extends TestCase
{
    private const CSV = "1,Lelit,Bianca,5\n2,Hario,V60,7\n3,Bialetti,Moka,2\n";

    private string $basePath;
    private string $csv;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/fiquela-into-numeric-' . uniqid();
        mkdir($this->basePath, 0775, true);
        $this->csv = $this->basePath . '/noheader.csv';
        file_put_contents($this->csv, self::CSV);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->basePath . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->basePath);
    }

    private function noHeader(string $tail = ''): \FQL\Interface\Results
    {
        $sql = sprintf('SELECT * FROM csv(%s, useHeader: "0") %s', $this->csv, $tail);
        return Provider::compile($sql)->toQuery()->execute();
    }

    /**
     * @return list<array<int|string, mixed>>
     */
    private function rows(string $tail): array
    {
        return iterator_to_array($this->noHeader($tail)->fetchAll(), false);
    }

    private function read(string $file): string
    {
        $content = file_get_contents($file);
        $this->assertIsString($content);
        return $content;
    }

    public function testJsonWritesObjectsWithTextKeys(): void
    {
        $target = $this->basePath . '/out.json';
        $this->noHeader()->into(new FileQuery(sprintf('json(%s)', $target)));

        $decoded = json_decode($this->read($target));
        $this->assertIsArray($decoded);
        $this->assertCount(3, $decoded);
        $this->assertInstanceOf(\stdClass::class, $decoded[0]);
        $this->assertSame(['0' => '1', '1' => 'Lelit', '2' => 'Bianca', '3' => '5'], (array) $decoded[0]);
        $this->assertStringContainsString('"1": "Lelit"', $this->read($target));
    }

    public function testNdJsonWritesObjectsWithTextKeys(): void
    {
        $target = $this->basePath . '/out.ndjson';
        $this->noHeader()->into(sprintf('ndjson(%s)', $target));

        $lines = file($target, FILE_IGNORE_NEW_LINES);
        $this->assertSame([
            '{"0":"1","1":"Lelit","2":"Bianca","3":"5"}',
            '{"0":"2","1":"Hario","2":"V60","3":"7"}',
            '{"0":"3","1":"Bialetti","2":"Moka","3":"2"}',
        ], $lines);
    }

    public function testCsvWritesTheKeysAsHeader(): void
    {
        $target = $this->basePath . '/out.csv';
        $this->noHeader()->into(sprintf('csv(%s)', $target));

        $this->assertSame("0,1,2,3\n" . self::CSV, $this->read($target));
    }

    public function testXlsxWritesTheKeysAsTextHeader(): void
    {
        $target = $this->basePath . '/out.xlsx';
        $this->noHeader()->into(sprintf('xlsx(%s)', $target));

        $this->assertSame(['0', '1', '2', '3'], $this->firstRow(new XlsxReader(), $target));
        $rows = iterator_to_array(Xls::open($target)->getStream('*'));
        $this->assertSame([0 => '1', 1 => 'Lelit', 2 => 'Bianca', 3 => '5'], $rows[0]);
    }

    public function testOdsWritesTheKeysAsTextHeader(): void
    {
        $target = $this->basePath . '/out.ods';
        $this->noHeader()->into(sprintf('ods(%s)', $target));

        $this->assertSame(['0', '1', '2', '3'], $this->firstRow(new OdsReader(), $target));
        $rows = iterator_to_array(Ods::open($target)->getStream('*'));
        $this->assertSame([0 => '1', 1 => 'Lelit', 2 => 'Bianca', 3 => '5'], $rows[0]);
    }

    public function testXmlPrefixesNamesThatStartWithADigit(): void
    {
        $target = $this->basePath . '/out.xml';
        $this->noHeader()->into(sprintf('xml(%s).SHOP.ITEM', $target));

        $xml = simplexml_load_file($target);
        $this->assertNotFalse($xml);
        $this->assertCount(3, $xml->ITEM);
        $this->assertSame('1', (string) $xml->ITEM[0]->field_0);
        $this->assertSame('Lelit', (string) $xml->ITEM[0]->field_1);
        $this->assertSame('2', (string) $xml->ITEM[2]->field_3);
        $this->assertStringNotContainsString('<item>', $this->read($target));
    }

    public function testRowWithTextAndIntegerKeysIsWrittenWhole(): void
    {
        $results = new InMemory([
            ['name' => 'A', 0 => 'x', 5 => ['k' => 'v']],
            ['name' => 'B', 0 => 'y', 5 => null],
        ]);

        $results->into(sprintf('json(%s)', $this->basePath . '/mixed.json'));
        $this->assertSame(
            [['name' => 'A', '0' => 'x', '5' => ['k' => 'v']], ['name' => 'B', '0' => 'y', '5' => null]],
            json_decode($this->read($this->basePath . '/mixed.json'), true)
        );

        $results->into(sprintf('csv(%s)', $this->basePath . '/mixed.csv'));
        $this->assertSame("name,0,5\nA,x,\"{\"\"k\"\":\"\"v\"\"}\"\nB,y,\n", $this->read($this->basePath . '/mixed.csv'));

        $results->into(sprintf('xml(%s)', $this->basePath . '/mixed.xml'));
        $xml = simplexml_load_file($this->basePath . '/mixed.xml');
        $this->assertNotFalse($xml);
        $this->assertSame('A', (string) $xml->row[0]->name);
        $this->assertSame('x', (string) $xml->row[0]->field_0);
        $this->assertSame('v', (string) $xml->row[0]->field_5->k);
    }

    public function testXmlRefusesAColumnNamedAsTheRewrittenIntegerKey(): void
    {
        // The column 0 is <field_0>, so the column field_0 next to it would merge with it.
        $results = new InMemory([[0 => 'x', 'field_0' => 'y']]);
        $this->expectException(\FQL\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('the keys "0" and "field_0" are both written as <field_0>');
        $results->into(sprintf('xml(%s)', $this->basePath . '/collide.xml'));
    }

    public function testListValueInsideARowStaysAList(): void
    {
        $results = new InMemory([['id' => 1, 'tags' => ['a', 'b']]]);
        $results->into(sprintf('ndjson(%s)', $this->basePath . '/tags.ndjson'));
        $this->assertSame('{"id":1,"tags":["a","b"]}', trim($this->read($this->basePath . '/tags.ndjson')));
    }

    public function testWhereOrderByAndSelectReadIntegerKeys(): void
    {
        $this->assertSame(['2', '3'], array_column($this->rows('WHERE `2` != "Bianca"'), 0));
        $this->assertSame(['3', '1', '2'], array_column($this->rows('ORDER BY `3`'), 0));
        $this->assertSame(['2', '1', '3'], array_column($this->rows('ORDER BY `3` DESC'), 0));

        $sql = sprintf('SELECT `1`, `3` FROM csv(%s, useHeader: "0")', $this->csv);
        $this->assertSame(
            [[1 => 'Lelit', 3 => '5'], [1 => 'Hario', 3 => '7'], [1 => 'Bialetti', 3 => '2']],
            iterator_to_array(Provider::compile($sql)->toQuery()->execute()->fetchAll(), false)
        );
    }

    /**
     * @return list<mixed>
     */
    private function firstRow(XlsxReader|OdsReader $reader, string $file): array
    {
        $reader->open($file);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    return array_map(static fn ($cell) => $cell->getValue(), $row->getCells());
                }
            }
        } finally {
            $reader->close();
        }
        return [];
    }
}
