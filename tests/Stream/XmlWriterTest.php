<?php

namespace Stream;

use FQL\Exception\InvalidArgumentException;
use FQL\Query\FileQuery;
use FQL\Query\Provider;
use FQL\Stream\Writers\XmlWriter;
use PHPUnit\Framework\TestCase;

/**
 * XmlWriter writes nested arrays as elements, the reverse of how XmlProvider reads
 * them, and rewrites names that are not valid XML names.
 */
class XmlWriterTest extends TestCase
{
    private string $target;

    protected function setUp(): void
    {
        $this->target = sys_get_temp_dir() . '/fql-xml-writer-' . uniqid() . '.xml';
    }

    protected function tearDown(): void
    {
        if (is_file($this->target)) {
            unlink($this->target);
        }
    }

    public function testListRepeatsItsElementInsideTheParent(): void
    {
        $xml = $this->write([
            [
                'name' => 'Towel',
                'VARIANTS' => ['VARIANT' => [
                    ['code' => '1', 'size' => '30x50'],
                    ['code' => '2', 'size' => '50x90'],
                ]],
            ],
        ]);

        $this->assertSame(
            '<ITEM><name>Towel</name><VARIANTS>'
            . '<VARIANT><code>1</code><size>30x50</size></VARIANT>'
            . '<VARIANT><code>2</code><size>50x90</size></VARIANT>'
            . '</VARIANTS></ITEM>',
            $xml
        );
    }

    public function testListAtRowLevelRepeatsTheColumnElement(): void
    {
        $xml = $this->write([['tag' => ['a', 'b']]]);

        $this->assertSame('<ITEM><tag>a</tag><tag>b</tag></ITEM>', $xml);
    }

    public function testEmptyListWritesNoElement(): void
    {
        $xml = $this->write([['name' => 'x', 'VARIANTS' => ['VARIANT' => []], 'tag' => []]]);

        $this->assertSame('<ITEM><name>x</name><VARIANTS/></ITEM>', $xml);
    }

    public function testAttributesAndText(): void
    {
        $xml = $this->write([
            [
                '@attributes' => ['id' => 7],
                'price' => ['@attributes' => ['currency' => 'CZK'], 'value' => '100'],
                'param' => ['name' => 'color', 'value' => 'red'],
            ],
        ]);

        $this->assertSame(
            '<ITEM id="7"><price currency="CZK">100</price>'
            . '<param><name>color</name><value>red</value></param></ITEM>',
            $xml
        );
    }

    public function testScalarsNullAndListInsideList(): void
    {
        $xml = $this->write([['flag' => true, 'empty' => null, 'text' => '', 'matrix' => [[1, 2], [3]]]]);

        $this->assertSame(
            '<ITEM><flag>1</flag><empty></empty><text></text>'
            . '<matrix><item>1</item><item>2</item></matrix><matrix><item>3</item></matrix></ITEM>',
            $xml
        );
    }

    public function testInvalidNamesAreRewrittenAndKeepDiacritics(): void
    {
        $xml = $this->write([[
            'stock:Horný sklad' => 5,
            'Kód' => 'A',
            '1st' => 'x',
            'a/b' => 'y',
            '' => 'z',
            'ª' => 'w',
        ]]);

        $this->assertSame(
            '<ITEM><stock_Horný_sklad>5</stock_Horný_sklad><Kód>A</Kód>'
            . '<field_1st>x</field_1st><a_b>y</a_b><field_>z</field_><_>w</_></ITEM>',
            $xml
        );
    }

    public function testOutputIsNamespaceWellFormed(): void
    {
        $this->write([['g:price' => 1, 'x' => ['y:z' => ['@attributes' => ['a:b' => 'c'], 'value' => 'd']]]]);

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $this->assertTrue($dom->load($this->target));
            $this->assertSame([], libxml_get_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function testWrittenNestingReadsBackWithTheSamePath(): void
    {
        $this->write([
            ['name' => 'Towel', 'VARIANTS' => ['VARIANT' => [['code' => '1'], ['code' => '2']]]],
        ]);

        $rows = iterator_to_array(
            Provider::fromFileQuery(sprintf('xml(%s).SHOP.ITEM', $this->target))
                ->select('name, VARIANTS.VARIANT[].code AS codes')
                ->execute()
                ->fetchAll(),
            false
        );

        $this->assertSame([['name' => 'Towel', 'codes' => ['1', '2']]], $rows);
    }

    /**
     * @return array<string, array{list<array<int|string, mixed>>, string}>
     */
    public static function collidingRows(): array
    {
        return [
            'column 0 and field_0' => [[[0 => 'a', 'field_0' => 'b']], '"0" and "field_0" are both written as <field_0>'],
            'space and underscore' => [[['a b' => 1, 'a_b' => 2]], '"a b" and "a_b" are both written as <a_b>'],
            'nested element' => [
                [['id' => 1, 'info' => ['x:y' => 1, 'x_y' => 2]]],
                '"x:y" and "x_y" are both written as <x_y>',
            ],
            'inside a list' => [
                [['VARIANT' => [['code' => 1], ['1code' => 1, 'field_1code' => 2]]]],
                '"1code" and "field_1code" are both written as <field_1code>',
            ],
            'attributes' => [
                [['price' => ['@attributes' => ['cur ency' => 'a', 'cur_ency' => 'b'], 'value' => 1]]],
                '"cur ency" and "cur_ency" are both written as the attribute cur_ency',
            ],
            'second row' => [[['ok' => 1], [7 => 'a', 'field_7' => 'b']], '"7" and "field_7" are both written as <field_7>'],
        ];
    }

    /**
     * @param list<array<int|string, mixed>> $rows
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('collidingRows')]
    public function testKeysWrittenUnderTheSameNameThrowBeforeTheRowIsWritten(array $rows, string $message): void
    {
        $writer = new XmlWriter(new FileQuery(sprintf('xml(%s).SHOP.ITEM', $this->target)));
        $written = 0;
        try {
            foreach ($rows as $row) {
                $writer->write($row);
                $written++;
            }
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringContainsString('give one of them a different alias', $e->getMessage());
        }
        $writer->close();

        // The rows before were written whole, nothing of the row that throws.
        $this->assertSame(count($rows) - 1, $written);
        $xml = simplexml_load_file($this->target);
        $this->assertNotFalse($xml);
        $this->assertCount($written, $xml->ITEM);
    }

    public function testDistinctNamesAndRepeatedListElementsAreWritten(): void
    {
        $xml = $this->write([[0 => 'a', 'name' => 'x', 'tag' => ['p', 'q'], 'matrix' => [[1], [2]]]]);

        $this->assertSame(
            '<ITEM><field_0>a</field_0><name>x</name><tag>p</tag><tag>q</tag>'
            . '<matrix><item>1</item></matrix><matrix><item>2</item></matrix></ITEM>',
            $xml
        );
    }

    /**
     * Writes the rows as `SHOP.ITEM` and returns the `<ITEM>` elements without
     * indentation.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function write(array $rows): string
    {
        $writer = new XmlWriter(new FileQuery(sprintf('xml(%s).SHOP.ITEM', $this->target)));
        foreach ($rows as $row) {
            $writer->write($row);
        }
        $writer->close();

        $content = (string) file_get_contents($this->target);
        $body = (string) preg_replace('/>\s+</', '><', $content);
        $start = strpos($body, '<SHOP>');
        $this->assertNotFalse($start);

        return substr($body, $start + strlen('<SHOP>'), -strlen('</SHOP>') - 1);
    }
}
