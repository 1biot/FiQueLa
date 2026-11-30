<?php

namespace SQL\Support;

use FQL\Exception\AliasException;
use FQL\Sql\Support\AliasPath;
use FQL\Sql\Support\FieldListSplitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AliasPathTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function plainAliases(): array
    {
        return [
            'identifier' => ['stockAmount'],
            'with space' => ['Kód objednávky'],
            'backticked dot' => ['`a.b`'],
            'backticked brackets' => ['`tags[]`'],
            'double quoted' => ['"a.b"'],
            'single quoted' => ["'a.b'"],
        ];
    }

    #[DataProvider('plainAliases')]
    public function testPlainAliasIsNotAPath(string $alias): void
    {
        $this->assertNull(AliasPath::parse($alias));
    }

    /**
     * @return array<string, array{string, list<string>, bool}>
     */
    public static function pathAliases(): array
    {
        return [
            'two segments' => ['VARIANTS.VARIANT', ['VARIANTS', 'VARIANT'], false],
            'list' => ['VARIANTS.VARIANT[]', ['VARIANTS', 'VARIANT'], true],
            'single segment list' => ['tags[]', ['tags'], true],
            'attributes' => ['@attributes.id', ['@attributes', 'id'], false],
            'backticked segment' => ['`a.b`.c', ['a.b', 'c'], false],
            'backticked last segment list' => ['a.`b c`[]', ['a', 'b c'], true],
            'deep' => ['a.b.c.d', ['a', 'b', 'c', 'd'], false],
        ];
    }

    /**
     * @param list<string> $segments
     */
    #[DataProvider('pathAliases')]
    public function testPathAlias(string $alias, array $segments, bool $list): void
    {
        $path = AliasPath::parse($alias);

        $this->assertNotNull($path);
        $this->assertSame($segments, $path->segments);
        $this->assertSame($list, $path->list);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidAliases(): array
    {
        return [
            'brackets in the middle' => ['a[].b', '[] is allowed only at the end'],
            'double brackets' => ['a[][]', '[] is allowed only at the end'],
            'index' => ['a[0]', 'only [] is allowed'],
            'closing bracket' => ['a]', 'only [] is allowed'],
            'leading dot' => ['.a', 'empty segment'],
            'trailing dot' => ['a.', 'empty segment'],
            'double dot' => ['a..b', 'empty segment'],
            'brackets alone' => ['[]', '[] must follow a segment'],
            'unclosed backtick' => ['a.`b', 'unclosed backtick'],
            'empty backticks' => ['a.``', 'empty segment'],
            'partly backticked' => ['a`b`.c', 'a backticked part must be a whole segment'],
            'text after backticks' => ['`a`b.c', 'a backticked part must be a whole segment'],
            'wildcard' => ['a.*', '* is not allowed'],
        ];
    }

    #[DataProvider('invalidAliases')]
    public function testInvalidPathThrows(string $alias, string $reason): void
    {
        $this->expectException(AliasException::class);
        $this->expectExceptionMessage(sprintf('Invalid alias "%s": %s', $alias, $reason));

        AliasPath::parse($alias);
    }

    public function testSegmentsOf(): void
    {
        $this->assertSame(['a', 'b'], AliasPath::segmentsOf('a.b', true));
        $this->assertSame(['a.b'], AliasPath::segmentsOf('a.b', false));
        $this->assertSame(['a.b'], AliasPath::segmentsOf('`a.b`', true));
        $this->assertSame(['a.b'], AliasPath::segmentsOf('"a.b"', true));
        $this->assertSame(['name'], AliasPath::segmentsOf('name', true));
    }

    public function testCollides(): void
    {
        $this->assertTrue(AliasPath::collides(['a'], ['a', 'b']));
        $this->assertTrue(AliasPath::collides(['a', 'b'], ['a']));
        $this->assertTrue(AliasPath::collides(['a', 'b'], ['a', 'b']));
        $this->assertTrue(AliasPath::collides(['a', 'b'], ['a', 'b', 'c']));
        $this->assertFalse(AliasPath::collides(['a', 'b'], ['a', 'c']));
        $this->assertFalse(AliasPath::collides(['a.b'], ['a', 'c']));
        $this->assertFalse(AliasPath::collides(['a'], ['a']), 'equal plain keys are reported as a duplicate field');
    }

    public function testUnquote(): void
    {
        $this->assertSame('Kód objednávky', AliasPath::unquote('`Kód objednávky`'));
        $this->assertSame('`a.b`', AliasPath::unquote('`a.b`'));
        $this->assertSame('`tags[]`', AliasPath::unquote('`tags[]`'));
        $this->assertSame('`a`.b', AliasPath::unquote('`a`.b'));
        $this->assertSame('a.b', AliasPath::unquote('a.b'));
    }

    public function testToList(): void
    {
        $this->assertSame([], AliasPath::toList(null));
        $this->assertSame([1, 2], AliasPath::toList([1, 2]));
        $this->assertSame([], AliasPath::toList([]));
        $this->assertSame(['x'], AliasPath::toList('x'));
        $this->assertSame([['a' => 1]], AliasPath::toList(['a' => 1]));
    }

    public function testFieldListSplitterKeepsBackticksThatMakeAliasLiteral(): void
    {
        $this->assertSame('`a.b`', FieldListSplitter::splitAlias('name AS `a.b`')['alias']);
        $this->assertSame('a.b[]', FieldListSplitter::splitAlias('name AS a.b[]')['alias']);
    }
}
