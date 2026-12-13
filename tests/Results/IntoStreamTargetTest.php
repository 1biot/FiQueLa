<?php

namespace Results;

use FQL\Exception\FileAlreadyExistsException;
use FQL\Query\Provider;
use FQL\Results\InMemory;
use PHPUnit\Framework\TestCase;

/**
 * A target on the local file system is written aside and created at the end; a target
 * that is a stream (php://output, a stream wrapper) is written directly, as before, and
 * a file:// URL is a local path.
 */
class IntoStreamTargetTest extends TestCase
{
    private string $dir;
    private string $cwd;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fql-into-stream-' . uniqid();
        mkdir($this->dir, 0775, true);
        $this->cwd = (string) getcwd();
        chdir($this->dir);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        $this->removeTree($this->dir);
    }

    public function testAStreamTargetIsWrittenDirectly(): void
    {
        $this->expectOutputString("id,name\n1,Lelit\n");
        $result = (new InMemory([['id' => 1, 'name' => 'Lelit']]))->into('csv("php://output")');

        $this->assertSame('php://output', $result?->file);
        $this->assertSame([], $this->filesIn($this->dir), 'Nothing is written to the current folder');
    }

    public function testASpreadsheetToAStreamIsWrittenWhole(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ext-zip is needed for XLSX and ODS');
        }
        foreach (['xlsx', 'ods'] as $format) {
            ob_start();
            try {
                (new InMemory([['id' => 1]]))->into(sprintf('%s("php://output")', $format));
            } finally {
                $bytes = (string) ob_get_clean();
            }
            $this->assertStringStartsWith('PK', $bytes, $format);
        }
        $this->assertSame([], $this->filesIn($this->dir));
    }

    public function testAFileUrlIsALocalPath(): void
    {
        $target = $this->dir . '/sub/out.ndjson';
        $result = (new InMemory([['id' => 1], ['id' => 2]]))->into(sprintf('ndjson("file://%s")', $target));

        $this->assertSame("{\"id\":1}\n{\"id\":2}\n", file_get_contents($target));
        $this->assertSame(['sub/out.ndjson'], $this->filesIn($this->dir));
        // The file query returned is the file written, and opens it.
        $this->assertSame(realpath($target), $result?->file);
        $this->assertSame([['id' => 1], ['id' => 2]], $this->read((string) $result));
    }

    public function testAFileUrlOnLocalhostIsALocalAbsolutePath(): void
    {
        // PHP opens file://localhost/a/b as /a/b.
        $target = $this->dir . '/out.ndjson';
        $result = (new InMemory([['id' => 1], ['id' => 2]]))->into(sprintf('ndjson("file://localhost%s")', $target));

        $this->assertSame("{\"id\":1}\n{\"id\":2}\n", file_get_contents($target));
        $this->assertSame(['out.ndjson'], $this->filesIn($this->dir), 'No folder localhost in the current folder');
        $this->assertSame(realpath($target), $result?->file);
        $this->assertSame([['id' => 1], ['id' => 2]], $this->read((string) $result));
    }

    public function testASpreadsheetAtAFileUrlIsChecked(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ext-zip is needed for XLSX and ODS');
        }
        $target = $this->dir . '/out.xlsx';
        (new InMemory([['id' => 1]]))->into(sprintf('xlsx("file://%s")', $target));

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($target, \ZipArchive::CHECKCONS));
        $zip->close();
    }

    public function testAFileUrlThatExistsIsNotReplaced(): void
    {
        $target = $this->dir . '/out.json';
        file_put_contents($target, 'keep');

        try {
            (new InMemory([['id' => 1]]))->into(sprintf('json("file://%s")', $target));
            $this->fail('Expected FileAlreadyExistsException');
        } catch (FileAlreadyExistsException) {
        }
        $this->assertSame('keep', file_get_contents($target));
        $this->assertSame(['out.json'], $this->filesIn($this->dir));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function read(string $fileQuery): array
    {
        return iterator_to_array(Provider::fromFileQuery($fileQuery)->execute()->fetchAll(), false);
    }

    /**
     * @return list<string> every file and folder below `$dir`, relative, sorted
     */
    private function filesIn(string $dir): array
    {
        $found = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            if ($item->isFile()) {
                $found[] = substr((string) $item, strlen($dir) + 1);
            } elseif (count(scandir((string) $item) ?: []) === 2) {
                $found[] = substr((string) $item, strlen($dir) + 1) . '/';
            }
        }
        sort($found);
        return $found;
    }

    private function removeTree(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }
}
