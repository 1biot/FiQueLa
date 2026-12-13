<?php

namespace Results;

use FQL\Exception\UnableOpenFileException;
use FQL\Exception\UnexpectedValueException;
use FQL\Query\Provider;
use FQL\Results\InMemory;
use PHPUnit\Framework\TestCase;

/**
 * The target of into() is resolved as the file system resolves it, each `..` after the
 * part before it: the file is written there, the target is created there, and a failed
 * export removes what it made there.
 */
class IntoTargetPathTest extends TestCase
{
    private string $dir;
    private string $cwd;

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/fql-into-path-' . uniqid();
        mkdir($this->dir, 0775, true);
        $this->cwd = (string) getcwd();
        chdir($this->dir);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        $this->removeTree($this->dir);
    }

    public function testDotDotAfterAMissingFolderReachesAnExistingOne(): void
    {
        mkdir($this->dir . '/existing');
        $result = (new InMemory([['id' => 1], ['id' => 2]]))->into('ndjson("missing/../existing/out.ndjson")');

        $this->assertSame(['existing/out.ndjson'], $this->filesIn($this->dir));
        // The file query returned is the file written, and opens it.
        $this->assertSame($this->dir . '/existing/out.ndjson', $result?->file);
        $this->assertSame([['id' => 1], ['id' => 2]], $this->read((string) $result));
    }

    public function testDotDotAfterAMissingFolderCreatesTheFolderAfterIt(): void
    {
        (new InMemory([['id' => 1]]))->into('csv(missing/../created/out.csv)');

        $this->assertSame(['created/out.csv'], $this->filesIn($this->dir));
    }

    public function testDotDotAfterASymlinkGoesUpFromWhereItPoints(): void
    {
        mkdir($this->dir . '/releases/v2', 0775, true);
        symlink($this->dir . '/releases/v2', $this->dir . '/current');

        (new InMemory([['id' => 1]]))->into('csv(current/../exports/out.csv)');

        $this->assertSame(['current@', 'releases/exports/out.csv', 'releases/v2/'], $this->filesIn($this->dir));
    }

    public function testAFailedExportThroughDotDotLeavesNothing(): void
    {
        mkdir($this->dir . '/existing');
        foreach (['missing/../existing/out.json', 'missing/../created/deeper/out.json'] as $target) {
            try {
                (new InMemory([['id' => 1], ['name' => "Caf\xE9"]]))->into(sprintf('json(%s)', $target));
                $this->fail('Expected UnexpectedValueException');
            } catch (UnexpectedValueException) {
            }
        }

        $this->assertSame(['existing/'], $this->filesIn($this->dir));
    }

    public function testATargetThatNamesAFolderIsRefusedBeforeWriting(): void
    {
        foreach (['out.csv/', 'sub/..', 'sub/.'] as $target) {
            try {
                (new InMemory([['id' => 1]]))->into(sprintf('csv(%s)', $target));
                $this->fail(sprintf('Expected UnableOpenFileException for "%s"', $target));
            } catch (UnableOpenFileException $e) {
                $this->assertStringContainsString('names a folder', $e->getMessage());
            }
        }
        $this->assertSame([], $this->filesIn($this->dir));
    }

    public function testAnErrorNamesTheTargetNotTheTemporaryFile(): void
    {
        mkdir($this->dir . '/locked');
        chmod($this->dir . '/locked', 0555);
        try {
            if (is_writable($this->dir . '/locked')) {
                $this->markTestSkipped('Permissions do not apply (root)');
            }
            (new InMemory([['id' => 1]]))->into('ndjson(locked/out.ndjson)');
            $this->fail('Expected UnableOpenFileException');
        } catch (UnableOpenFileException $e) {
            $this->assertStringContainsString('locked/out.ndjson', $e->getMessage());
            $this->assertStringNotContainsString('.fiquela-', $e->getMessage());
        } finally {
            chmod($this->dir . '/locked', 0775);
        }
    }

    public function testASchemeOfOneLetterIsAPath(): void
    {
        // PHP reads `x://` as a stream only with a scheme of two or more characters;
        // `C://data/out.csv` is a path on Windows.
        (new InMemory([['id' => 1]]))->into('csv("x://out.csv")');

        $this->assertSame(['x:/out.csv'], $this->filesIn($this->dir));
    }

    public function testTheFileQueryReturnedKeepsTheFormatParametersAndSelector(): void
    {
        mkdir($this->dir . '/existing');
        $result = (new InMemory([['id' => 1, 'name' => 'Kůň'], ['id' => 2, 'name' => 'Ďábel']]))
            ->into('xml("missing/../existing/out.xml", "utf-16").items.item');

        $this->assertSame(['existing/out.xml'], $this->filesIn($this->dir));
        $this->assertSame($this->dir . '/existing/out.xml', $result?->file);
        $this->assertSame('xml', $result->format);
        $this->assertSame('utf-16', $result->getParam('encoding'));
        $this->assertSame('items.item', $result->query);
        $this->assertSame(
            [['id' => '1', 'name' => 'Kůň'], ['id' => '2', 'name' => 'Ďábel']],
            $this->read((string) $result)
        );
    }

    public function testAFileUrlWithAnotherHostIsNotWritten(): void
    {
        // PHP opens no file:// URL with a host other than localhost.
        try {
            (new InMemory([['id' => 1]]))->into(sprintf('ndjson("file://server%s/out.ndjson")', $this->dir));
            $this->fail('Expected UnableOpenFileException');
        } catch (UnableOpenFileException $e) {
            $this->assertStringContainsString('file://server', $e->getMessage());
        }
        $this->assertSame([], $this->filesIn($this->dir));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function read(string $fileQuery): array
    {
        return iterator_to_array(Provider::fromFileQuery($fileQuery)->execute()->fetchAll(), false);
    }

    /**
     * @return list<string> files (and empty folders with `/`, symlinks with `@`) below `$dir`
     */
    private function filesIn(string $dir): array
    {
        $found = [];
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $path = $dir . '/' . $name;
            if (is_link($path)) {
                $found[] = $name . '@';
            } elseif (is_dir($path)) {
                $inside = $this->filesIn($path);
                if ($inside === []) {
                    $found[] = $name . '/';
                }
                foreach ($inside as $item) {
                    $found[] = $name . '/' . $item;
                }
            } else {
                $found[] = $name;
            }
        }
        sort($found);
        return $found;
    }

    private function removeTree(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }
}
