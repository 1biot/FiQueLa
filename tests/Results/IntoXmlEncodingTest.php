<?php

namespace Results;

use FQL\Query\Provider;
use FQL\Results\InMemory;
use PHPUnit\Framework\TestCase;

/**
 * XML in an encoding with zero bytes (UTF-16) is written whole: the XML is passed on as
 * bytes, never as a C string, so nothing is cut at the first zero byte.
 */
class IntoXmlEncodingTest extends TestCase
{
    private const ROWS = 3000;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fql-into-xml-encoding-' . uniqid();
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $file) {
            unlink($this->dir . '/' . $file);
        }
        rmdir($this->dir);
    }

    public function testUtf16IsWrittenWholeAndReadsBack(): void
    {
        $rows = [];
        for ($id = 1; $id <= self::ROWS; $id++) {
            $rows[] = ['id' => $id, 'name' => $this->cafeName($id)];
        }
        $target = $this->dir . '/out.xml';
        $result = (new InMemory($rows))->into(sprintf('xml(%s, "utf-16")', $target));

        $bytes = (string) file_get_contents($target);
        // Several parts of about 64 KB while the rows come, and the rest on close.
        $this->assertGreaterThan(3 * 65536, strlen($bytes));
        $text = mb_convert_encoding($bytes, 'UTF-8', 'UTF-16');
        // libxml 2.9 writes the name of the encoding in capitals, 2.15 as given; XML ignores case there.
        $this->assertMatchesRegularExpression('/^\x{FEFF}?<\?xml version="1\.0" encoding="utf-16"\?>/iu', $text);
        $this->assertStringEndsWith("</rows>\n", $text);

        $xml = simplexml_load_file($target);
        $this->assertNotFalse($xml, 'The file is well-formed XML');
        $this->assertCount(self::ROWS, $xml->row);
        $this->assertSame($this->cafeName(1), (string) $xml->row[0]->name);
        $this->assertSame($this->cafeName(self::ROWS), (string) $xml->row[self::ROWS - 1]->name);

        $read = iterator_to_array(Provider::fromFileQuery((string) $result)->execute()->fetchAll(), false);
        $this->assertCount(self::ROWS, $read);
        $this->assertSame(['id' => '1', 'name' => $this->cafeName(1)], $read[0]);
        $this->assertSame(['id' => (string) self::ROWS, 'name' => $this->cafeName(self::ROWS)], $read[self::ROWS - 1]);
    }

    private function cafeName(int $id): string
    {
        return sprintf('Příliš žluťoučký kůň úpěl ďábelské ódy %d', $id);
    }
}
