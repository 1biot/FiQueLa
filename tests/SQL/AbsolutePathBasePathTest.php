<?php

namespace SQL;

use FQL\Exception\PathOutsideBaseException;
use FQL\Query\FileQuery;
use FQL\Sql\Lint\LintIssue;
use FQL\Sql\Provider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * With a base path, an absolute path is read as it is written – not joined to the
 * base – and must lie inside the base, as a relative path must.
 */
class AbsolutePathBasePathTest extends TestCase
{
    private string $dir;
    private string $base;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fql-absolute-base-' . uniqid();
        $this->base = $this->dir . '/base';
        mkdir($this->base, 0775, true);
        file_put_contents($this->base . '/products.json', '[{"id":1},{"id":2}]');
        file_put_contents($this->dir . '/outside.json', '[{"id":3}]');
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    public function testAbsoluteSourceInsideTheBaseIsRead(): void
    {
        $sql = sprintf('SELECT id FROM json(%s/products.json)', $this->base);
        $rows = iterator_to_array(Provider::compile($sql, $this->base)->toQuery()->execute()->fetchAll(), false);
        $this->assertSame([['id' => 1], ['id' => 2]], $rows);
    }

    public function testAbsoluteSourceOutsideTheBaseThrows(): void
    {
        $this->expectException(PathOutsideBaseException::class);
        Provider::compile(sprintf('SELECT id FROM json(%s/outside.json)', $this->dir), $this->base)->toQuery();
    }

    public function testAbsoluteJoinOutsideTheBaseThrows(): void
    {
        $sql = sprintf(
            'SELECT id FROM json(%s/products.json) AS p JOIN json(%s/outside.json) AS o ON p.id = o.id',
            $this->base,
            $this->dir
        );
        $this->expectException(PathOutsideBaseException::class);
        Provider::compile($sql, $this->base)->toQuery();
    }

    public function testAbsoluteIntoInsideTheBaseIsWrittenWhereItPoints(): void
    {
        $sql = sprintf('SELECT id FROM json(products.json) INTO csv(%s/out/ids.csv)', $this->base);
        $query = Provider::compile($sql, $this->base)->toQuery();

        $into = $query->getInto();
        $this->assertInstanceOf(FileQuery::class, $into);
        $expected = realpath($this->base) . DIRECTORY_SEPARATOR . 'out' . DIRECTORY_SEPARATOR . 'ids.csv';
        $this->assertSame($expected, $into->file);

        $query->execute()->into($into);
        $this->assertSame("id\n1\n2\n", file_get_contents($expected));
        $this->assertDirectoryDoesNotExist($this->base . $this->base);
    }

    public function testAbsoluteIntoOutsideTheBaseThrows(): void
    {
        $sql = sprintf('SELECT id FROM json(products.json) INTO csv(%s/elsewhere/ids.csv)', $this->dir);
        try {
            Provider::compile($sql, $this->base)->toQuery();
            $this->fail('Expected PathOutsideBaseException');
        } catch (PathOutsideBaseException) {
            $this->assertDirectoryDoesNotExist($this->dir . '/elsewhere');
            $this->assertDirectoryDoesNotExist($this->base . $this->dir);
        }
    }

    public function testDotDotAfterASymlinkFollowsTheLink(): void
    {
        // base/shortcut -> base/current/products: shortcut/.. is base/current, not base.
        $this->makeShortcut();
        file_put_contents($this->base . '/current/data.json', '[{"file":"current"}]');
        file_put_contents($this->base . '/data.json', '[{"file":"base"}]');

        foreach ([$this->base . '/shortcut/../data.json', 'shortcut/../data.json'] as $path) {
            $sql = sprintf('SELECT file FROM json(%s)', $path);
            $rows = iterator_to_array(Provider::compile($sql, $this->base)->toQuery()->execute()->fetchAll(), false);
            $this->assertSame([['file' => 'current']], $rows, $path);
        }
    }

    public function testNewIntoTargetAfterASymlinkAndDotDotFollowsTheLink(): void
    {
        $this->makeShortcut();
        $sql = sprintf('SELECT id FROM json(products.json) INTO csv(%s/shortcut/../new/ids.csv)', $this->base);
        $query = Provider::compile($sql, $this->base)->toQuery();

        $into = $query->getInto();
        $this->assertInstanceOf(FileQuery::class, $into);
        $expected = implode(DIRECTORY_SEPARATOR, [realpath($this->base), 'current', 'new', 'ids.csv']);
        $this->assertSame($expected, $into->file);

        $query->execute()->into($into);
        $this->assertSame("id\n1\n2\n", file_get_contents($expected));
        $this->assertDirectoryDoesNotExist($this->base . '/new');
    }

    public function testDotDotAfterASymlinkOutOfTheBaseIsOutside(): void
    {
        // base/away -> outside/deep: away/../products.json is outside/products.json.
        mkdir($this->dir . '/outside/deep', 0775, true);
        file_put_contents($this->dir . '/outside/products.json', '[{"id":9}]');
        symlink($this->dir . '/outside/deep', $this->base . '/away');

        $this->expectException(PathOutsideBaseException::class);
        Provider::compile(sprintf('SELECT id FROM json(%s/away/../products.json)', $this->base), $this->base)->toQuery();
    }

    public function testIntoThroughASymlinkToAMissingFileOutsideThrows(): void
    {
        // base/ids.csv points to a file outside that does not exist yet.
        symlink($this->dir . '/escaped.csv', $this->base . '/ids.csv');
        try {
            Provider::compile('SELECT id FROM json(products.json) INTO csv(ids.csv)', $this->base)->toQuery();
            $this->fail('Expected PathOutsideBaseException');
        } catch (PathOutsideBaseException) {
            $this->assertFileDoesNotExist($this->dir . '/escaped.csv');
        }
    }

    public function testNewIntoTargetUnderASymlinkedFolderIsWrittenInItsTarget(): void
    {
        // base/linked -> base/real; also reached again after `..` through a folder that does not exist.
        mkdir($this->base . '/real');
        symlink($this->base . '/real', $this->base . '/linked');
        $real = realpath($this->base) . DIRECTORY_SEPARATOR . 'real';

        $cases = [
            'linked/new/ids.csv' => $real . DIRECTORY_SEPARATOR . 'new' . DIRECTORY_SEPARATOR . 'ids.csv',
            'missing/../linked/ids.csv' => $real . DIRECTORY_SEPARATOR . 'ids.csv',
        ];
        foreach ($cases as $target => $expected) {
            $sql = sprintf('SELECT id FROM json(products.json) INTO csv(%s)', $target);
            $query = Provider::compile($sql, $this->base)->toQuery();
            $into = $query->getInto();
            $this->assertInstanceOf(FileQuery::class, $into);
            $this->assertSame($expected, $into->file, $target);

            $query->execute()->into($into);
            $this->assertSame("id\n1\n2\n", file_get_contents($expected), $target);
        }
        $this->assertDirectoryDoesNotExist($this->base . '/missing');
    }

    public function testIntoThroughDotDotIntoASymlinkOutsideThrows(): void
    {
        // missing/.. is the base again, and base/away leads outside.
        mkdir($this->dir . '/away');
        symlink($this->dir . '/away', $this->base . '/away');
        try {
            Provider::compile('SELECT id FROM json(products.json) INTO csv(missing/../away/ids.csv)', $this->base)
                ->toQuery();
            $this->fail('Expected PathOutsideBaseException');
        } catch (PathOutsideBaseException) {
            $this->assertFileDoesNotExist($this->dir . '/away/ids.csv');
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function missingFolderProvider(): iterable
    {
        yield 'missing folder does not exist' => [false];
        yield 'missing folder exists' => [true];
    }

    #[DataProvider('missingFolderProvider')]
    public function testEachDotDotAppliesToThePathResolvedSoFar(bool $missingExists): void
    {
        // base/linked -> base/real/nested: missing/.. is the base, linked is real/nested,
        // and the second .. is real, whether or not the folder "missing" exists.
        mkdir($this->base . '/real/nested', 0775, true);
        symlink($this->base . '/real/nested', $this->base . '/linked');
        if ($missingExists) {
            mkdir($this->base . '/missing');
        }
        $expected = implode(DIRECTORY_SEPARATOR, [realpath($this->base), 'real', 'ids.csv']);

        $query = Provider::compile(
            'SELECT id FROM json(products.json) INTO csv(missing/../linked/../ids.csv)',
            $this->base
        )->toQuery();
        $into = $query->getInto();
        $this->assertInstanceOf(FileQuery::class, $into);
        $this->assertSame($expected, $into->file);

        $query->execute()->into($into);
        $this->assertSame("id\n1\n2\n", file_get_contents($expected));
        $this->assertFileDoesNotExist($this->base . '/ids.csv');
        $this->assertSame($missingExists, is_dir($this->base . '/missing'));
    }

    public function testLintReadsAbsolutePathsAgainstTheBase(): void
    {
        $sql = sprintf(
            'SELECT id FROM json(%s/products.json) JOIN json(%s/outside.json) AS o ON id = o.id'
                . ' JOIN json(%s/missing.json) AS m ON id = m.id INTO csv(%s/out.csv)',
            $this->base,
            $this->dir,
            $this->base,
            $this->dir
        );

        $issues = Provider::lint($sql, true, $this->base)->issues;

        $this->assertSame(
            [
                ['file-outside-base', $this->dir . '/outside.json'],
                ['file-not-found', $this->base . '/missing.json'],
                ['file-outside-base', $this->dir . '/out.csv'],
            ],
            array_map(fn (LintIssue $i): array => [$i->rule, $i->params['path']], $issues)
        );
    }

    public function testLintReportsASystemFileAsOutside(): void
    {
        $issues = Provider::lint('SELECT * FROM json(/etc/hosts)', true, $this->base)->issues;
        $this->assertSame(['file-outside-base'], array_map(fn (LintIssue $i): string => $i->rule, $issues));
    }

    public function testWithoutABasePathAnAbsolutePathIsReadAsWritten(): void
    {
        $sql = sprintf('SELECT id FROM json(%s/outside.json)', $this->dir);
        $rows = iterator_to_array(Provider::compile($sql)->toQuery()->execute()->fetchAll(), false);
        $this->assertSame([['id' => 3]], $rows);
    }

    private function makeShortcut(): void
    {
        mkdir($this->base . '/current/products', 0775, true);
        symlink($this->base . '/current/products', $this->base . '/shortcut');
    }

    private function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . DIRECTORY_SEPARATOR . $entry);
            }
        }
        rmdir($path);
    }
}
