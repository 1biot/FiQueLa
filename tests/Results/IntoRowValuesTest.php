<?php

namespace Results;

use FQL\Exception\UnexpectedValueException;
use FQL\Results\InMemory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * into() only reads the rows it writes: their values and types stay as they were, also
 * when a row holds references to the caller's variables, and also when the export fails.
 */
class IntoRowValuesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fql-into-values-' . uniqid();
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $file) {
            unlink($this->dir . '/' . $file);
        }
        rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formats(): iterable
    {
        foreach (['csv', 'json', 'ndjson', 'xml', 'xlsx', 'ods'] as $format) {
            yield $format => [$format];
        }
    }

    #[DataProvider('formats')]
    public function testWrittenRowsKeepTheirValuesAndTypes(string $format): void
    {
        $id = 7;
        $price = 12.5;
        $inStock = true;
        $note = null;
        $name = 'Lelit';
        $currency = 'EUR';
        $tag = 'espresso';
        $attributes = ['currency' => &$currency];
        $tags = [&$tag, 'grinder'];
        $info = ['note' => &$note];
        $row = [
            'id' => &$id,
            'name' => &$name,
            'price' => ['@attributes' => &$attributes, 'value' => &$price],
            'inStock' => &$inStock,
            'tags' => &$tags,
            'info' => &$info,
        ];

        $target = sprintf('%s/out.%s', $this->dir, $format);
        (new InMemory([$row]))->into(sprintf('%s(%s)', $format, $target));

        $this->assertFileExists($target);
        $this->assertSame(7, $id);
        $this->assertSame(12.5, $price);
        $this->assertTrue($inStock);
        $this->assertNull($note);
        $this->assertSame('Lelit', $name);
        $this->assertSame('EUR', $currency);
        $this->assertSame('espresso', $tag);
        $this->assertSame(
            [
                'id' => 7,
                'name' => 'Lelit',
                'price' => ['@attributes' => ['currency' => 'EUR'], 'value' => 12.5],
                'inStock' => true,
                'tags' => ['espresso', 'grinder'],
                'info' => ['note' => null],
            ],
            $row
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formatsRefusingText(): iterable
    {
        foreach (['json', 'ndjson', 'xml'] as $format) {
            yield $format => [$format];
        }
    }

    #[DataProvider('formatsRefusingText')]
    public function testRowsKeepTheirValuesAndTypesWhenTheExportFails(string $format): void
    {
        $id = 7;
        $price = 12.5;
        $currency = 'EUR';
        $attributes = ['currency' => &$currency];
        $first = ['id' => &$id, 'price' => ['@attributes' => &$attributes, 'value' => &$price]];

        // The second row fails at its last value, after the ones before it.
        $id2 = 8;
        $inStock = false;
        $tag = 'grinder';
        $tags = [&$tag];
        $second = ['id' => &$id2, 'inStock' => &$inStock, 'tags' => &$tags, 'name' => "Caf\xE9"];

        $target = sprintf('%s/out.%s', $this->dir, $format);
        try {
            (new InMemory([$first, $second]))->into(sprintf('%s(%s)', $format, $target));
            $this->fail('Expected UnexpectedValueException');
        } catch (UnexpectedValueException) {
        }

        $this->assertFileDoesNotExist($target);
        $this->assertSame(7, $id);
        $this->assertSame(12.5, $price);
        $this->assertSame('EUR', $currency);
        $this->assertSame(['id' => 7, 'price' => ['@attributes' => ['currency' => 'EUR'], 'value' => 12.5]], $first);
        $this->assertSame(8, $id2);
        $this->assertFalse($inStock);
        $this->assertSame('grinder', $tag);
        $this->assertSame(['id' => 8, 'inStock' => false, 'tags' => ['grinder'], 'name' => "Caf\xE9"], $second);
    }
}
