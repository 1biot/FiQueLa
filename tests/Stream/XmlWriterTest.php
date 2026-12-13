<?php

namespace Stream;

use FQL\Exception\InvalidArgumentException;
use FQL\Exception\UnableOpenFileException;
use FQL\Exception\UnexpectedValueException;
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

    /**
     * @return array<string, array{array<int|string, mixed>, string}>
     */
    public static function textXmlCannotHold(): array
    {
        return [
            'text not UTF-8' => [['name' => "Caf\xE9"], 'the text of <name> is not valid UTF-8'],
            'attribute not UTF-8' => [
                ['price' => ['@attributes' => ['cur' => "\xE9"], 'value' => 1]],
                'the attribute cur of <price> is not valid UTF-8',
            ],
            'value next to attributes' => [
                ['price' => ['@attributes' => ['cur' => 'EUR'], 'value' => "1\xE9"]],
                'the text of <price> is not valid UTF-8',
            ],
            'nested element' => [['info' => ['note' => "a\xFFb"]], 'the text of <note> is not valid UTF-8'],
            'item of a list' => [['tag' => ['ok', "b\xE9"]], 'the text of <tag> is not valid UTF-8'],
            'item of a list in a list' => [['matrix' => [["\xE9"]]], 'the text of <item> is not valid UTF-8'],
            'surrogate' => [['name' => "a\xED\xA0\x80b"], 'the text of <name> is not valid UTF-8'],
            'control character' => [['name' => "a\x01b"], 'the text of <name> holds U+0001'],
            'vertical tab' => [['name' => "a\x0Bb"], 'the text of <name> holds U+000B'],
            'U+FFFE' => [['name' => "a\u{FFFE}"], 'the text of <name> holds U+FFFE'],
            'object that is not JSON' => [
                ['data' => (object) ['v' => "\xE9"]],
                'the value of <data> cannot be written as JSON: Malformed UTF-8',
            ],
        ];
    }

    /**
     * @param array<int|string, mixed> $row
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('textXmlCannotHold')]
    public function testTextXmlCannotHoldThrowsBeforeTheRowIsWritten(array $row, string $message): void
    {
        $writer = new XmlWriter(new FileQuery(sprintf('xml(%s).SHOP.ITEM', $this->target)));
        $writer->write(['id' => 1]);
        try {
            $writer->write(['id' => 2] + $row);
            $this->fail('Expected UnexpectedValueException');
        } catch (UnexpectedValueException $e) {
            $this->assertStringContainsString('Cannot write XML: ' . $message, $e->getMessage());
        }
        $writer->write(['id' => 3]);
        $writer->close();

        // The file is well-formed and holds the other rows whole.
        $xml = simplexml_load_file($this->target);
        $this->assertNotFalse($xml);
        $ids = [];
        foreach ($xml->ITEM as $item) {
            $ids[] = (string) $item->id;
        }
        $this->assertSame(['1', '3'], $ids);
    }

    public function testEachValueIsTurnedIntoTextOnceAndWrittenAsChecked(): void
    {
        // Each object gives text XML can hold the first time, and a control character after.
        $values = [];
        foreach (['text', 'attribute', 'value', 'item', 'nested'] as $place) {
            $values[$place] = new XmlWriterChangingText($place);
        }
        $this->write([[
            'name' => $values['text'],
            'price' => ['@attributes' => ['cur' => $values['attribute']], 'value' => $values['value']],
            'tag' => ['plain', $values['item']],
            'info' => ['note' => $values['nested']],
        ]]);

        foreach ($values as $place => $value) {
            $this->assertSame(1, $value->calls, $place);
        }
        $xml = simplexml_load_file($this->target);
        $this->assertNotFalse($xml, 'The file is well-formed XML');
        $this->assertSame('text', (string) $xml->ITEM->name);
        $this->assertSame('attribute', (string) $xml->ITEM->price['cur']);
        $this->assertSame('value', (string) $xml->ITEM->price);
        $this->assertSame('item', (string) $xml->ITEM->tag[1]);
        $this->assertSame('nested', (string) $xml->ITEM->info->note);
    }

    public function testTextXmlHoldsIsWritten(): void
    {
        $text = "tab\tnew\nline \u{D7FF}\u{E000}\u{FFFD}\u{10000}\u{10FFFF} čaj <&>";
        $this->write([['name' => $text, 'price' => ['@attributes' => ['cur' => 'č€'], 'value' => 'é']]]);

        $xml = simplexml_load_file($this->target);
        $this->assertNotFalse($xml);
        $this->assertSame($text, (string) $xml->ITEM->name);
        $this->assertSame('č€', (string) $xml->ITEM->price['cur']);
        $this->assertSame('é', (string) $xml->ITEM->price);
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
    public function testXmlNotWrittenWholeThrowsAndSoDoesEveryLaterWrite(): void
    {
        $this->withShortWrites(function (string $file): void {
            XmlShortWriteStream::$capacity = 1000;
            $writer = new XmlWriter(new FileQuery(sprintf('xml("%s").SHOP.ITEM', $file)));
            // About 1 KB a row: the XML is written in parts of about 64 KB.
            $failedAt = null;
            for ($id = 1; $id <= 100 && $failedAt === null; $id++) {
                try {
                    $writer->write(['id' => $id, 'text' => str_repeat('x', 1000)]);
                } catch (UnableOpenFileException $e) {
                    $failedAt = $id;
                    $this->assertStringContainsString(sprintf('at row %d', $id), $e->getMessage());
                }
            }
            $this->assertNotNull($failedAt, 'A part not written whole throws');

            // Room again: the file stays incomplete, so nothing more is written.
            XmlShortWriteStream::$capacity = PHP_INT_MAX;
            try {
                $writer->write(['id' => 0]);
                $this->fail('Expected UnableOpenFileException: the file is incomplete');
            } catch (UnableOpenFileException $e) {
                $this->assertStringContainsString('the file is incomplete', $e->getMessage());
            }
            try {
                $writer->close();
                $this->fail('Expected UnableOpenFileException: the file is incomplete');
            } catch (UnableOpenFileException $e) {
                $this->assertStringContainsString('the file is incomplete', $e->getMessage());
            }
            $this->assertTrue(XmlShortWriteStream::$closed, 'close() closes the file also when it throws');
            $this->assertSame(1000, strlen(XmlShortWriteStream::$written));
            $writer->close();
        });
    }

    public function testTheEndOfTheDocumentWrittenInPartThrows(): void
    {
        $this->withShortWrites(function (string $file): void {
            // Room for every row, not for the closing tag of the root element.
            XmlShortWriteStream::$capacity = strlen($this->xmlOf([['id' => 1]], false)) + 3;
            $writer = new XmlWriter(new FileQuery(sprintf('xml("%s").SHOP.ITEM', $file)));
            $writer->write(['id' => 1]);
            try {
                $writer->close();
                $this->fail('Expected UnableOpenFileException');
            } catch (UnableOpenFileException $e) {
                $this->assertStringContainsString('at the end of the document', $e->getMessage());
            }
            $this->assertTrue(XmlShortWriteStream::$closed, 'close() closes the file also when it throws');
        });
    }

    public function testCloseReleasesTheFile(): void
    {
        $this->withShortWrites(function (string $file): void {
            XmlShortWriteStream::$capacity = PHP_INT_MAX;
            $writer = new XmlWriter(new FileQuery(sprintf('xml("%s").SHOP.ITEM', $file)));
            $writer->write(['id' => 1]);
            $writer->close();
            // The writer is still referenced: the file must be closed by close() itself
            // (a file kept open cannot be removed or replaced on Windows).
            $this->assertTrue(XmlShortWriteStream::$closed);
            $this->assertSame($this->xmlOf([['id' => 1]], true), XmlShortWriteStream::$written);
            $writer->close();
            $this->expectException(UnableOpenFileException::class);
            $this->expectExceptionMessage('the writer is closed');
            $writer->write(['id' => 2]);
        });
    }

    public function testAFileThatCannotBeOpenedThrows(): void
    {
        $this->expectException(UnableOpenFileException::class);
        new XmlWriter(new FileQuery(sprintf('xml(%s/missing-folder/out.xml)', sys_get_temp_dir())));
    }

    /**
     * The XML a writer writes to a plain file for these rows: the whole document, or
     * only what comes before the closing tag of the root element.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function xmlOf(array $rows, bool $closed): string
    {
        $writer = new XmlWriter(new FileQuery(sprintf('xml(%s).SHOP.ITEM', $this->target)));
        foreach ($rows as $row) {
            $writer->write($row);
        }
        $writer->close();
        $xml = (string) file_get_contents($this->target);
        unlink($this->target);
        return $closed ? $xml : substr($xml, 0, (int) strrpos($xml, '</SHOP>'));
    }

    private function withShortWrites(callable $test): void
    {
        stream_wrapper_register('fql-xml-short', XmlShortWriteStream::class);
        XmlShortWriteStream::$written = '';
        XmlShortWriteStream::$closed = false;
        try {
            $test('fql-xml-short://out.xml');
        } finally {
            stream_wrapper_unregister('fql-xml-short');
        }
    }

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

/** @internal Text XML can hold on the first call, a control character on every later one. */
final class XmlWriterChangingText implements \Stringable
{
    public int $calls = 0;

    public function __construct(private readonly string $text)
    {
    }

    public function __toString(): string
    {
        return ++$this->calls === 1 ? $this->text : "changed\x01";
    }
}

/** @internal A stream that takes only so many bytes. */
final class XmlShortWriteStream
{
    public static int $capacity = 0;
    public static string $written = '';
    public static bool $closed = false;

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $room = max(0, self::$capacity - strlen(self::$written));
        $taken = substr($data, 0, $room);
        self::$written .= $taken;
        return strlen($taken);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        self::$closed = true;
    }
}
