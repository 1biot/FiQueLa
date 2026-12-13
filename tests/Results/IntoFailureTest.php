<?php

namespace Results;

use FQL\Exception\FileAlreadyExistsException;
use FQL\Exception\InvalidArgumentException;
use FQL\Exception\QueryLogicException;
use FQL\Exception\UnexpectedValueException;
use FQL\Query\FileQuery;
use FQL\Results\InMemory;
use FQL\Sql\Provider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An INTO target is there only once every row is written and the writer is closed. A
 * failed export leaves nothing of its own behind, so the corrected query can write the
 * same file; a file that was there before is never replaced.
 */
class IntoFailureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fql-into-failure-' . uniqid();
        mkdir($this->dir, 0775, true);
        // The first row passes WHERE on the source field b; the second has no b.
        file_put_contents(
            $this->dir . '/brands.json',
            '[{"id":1,"brand":"Lelit","b":"keep"},{"id":2,"brand":"Hario"}]'
        );
        // The second row has keys that XML writes under the same name.
        file_put_contents($this->dir . '/keys.json', '[{"id":1,"x":1},{"0":"a","field_0":"b"}]');
        // windows-1250, read without its encoding the second row is not UTF-8.
        file_put_contents($this->dir . '/cafes.csv', "id,name\n1,Lelit\n2,Caf\xE9\n3,Hario\n");
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    /**
     * @return iterable<string, array{string, class-string<\Throwable>, string, string, string}>
     */
    public static function failingExports(): iterable
    {
        yield 'json, error while reading the second row' => [
            'SELECT id, LOWER(brand) AS b FROM json(brands.json) WHERE b = "keep" INTO json(out/brands.json)',
            QueryLogicException::class,
            'SELECT id, LOWER(brand) AS b FROM json(brands.json) INTO json(out/brands.json)',
            'out/brands.json',
            '"b": "hario"',
        ];
        yield 'xml, error while writing the second row' => [
            'SELECT * FROM json(keys.json) INTO xml(out/keys.xml)',
            InvalidArgumentException::class,
            'SELECT id FROM json(keys.json) INTO xml(out/keys.xml)',
            'out/keys.xml',
            '<id>1</id>',
        ];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('failingExports')]
    public function testAFailedExportLeavesNothingAndCanBeRepeated(
        string $failing,
        string $exception,
        string $corrected,
        string $target,
        string $written
    ): void {
        mkdir($this->dir . '/out');
        try {
            $this->export($failing);
            $this->fail('Expected ' . $exception);
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);
        }
        $this->assertFileDoesNotExist($this->dir . '/' . $target);
        $this->assertSame([], $this->filesIn($this->dir . '/out'));

        $this->export($corrected);
        $content = (string) file_get_contents($this->dir . '/' . $target);
        $this->assertStringContainsString($written, $content);
        $this->assertSame([basename($target)], $this->filesIn($this->dir . '/out'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function jsonFormats(): iterable
    {
        yield 'ndjson' => ['ndjson', 'out/cafes.ndjson'];
        yield 'json' => ['json', 'out/cafes.json'];
    }

    #[DataProvider('jsonFormats')]
    public function testARowThatIsNotValidJsonFailsTheWholeExport(string $format, string $target): void
    {
        mkdir($this->dir . '/out');
        try {
            $this->export(sprintf('SELECT id, name FROM csv(cafes.csv) INTO %s(%s)', $format, $target));
            $this->fail('Expected UnexpectedValueException');
        } catch (UnexpectedValueException $e) {
            $this->assertStringContainsString('Malformed UTF-8', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->dir . '/' . $target);
        $this->assertSame([], $this->filesIn($this->dir . '/out'));

        // With the encoding of the file every row is written.
        $this->export(sprintf('SELECT id, name FROM csv(cafes.csv, "windows-1250") INTO %s(%s)', $format, $target));
        $content = (string) file_get_contents($this->dir . '/' . $target);
        $rows = $format === 'ndjson'
            ? array_map(fn (string $line): mixed => json_decode($line, true), explode("\n", trim($content)))
            : json_decode($content, true);
        $this->assertSame(
            [['id' => '1', 'name' => 'Lelit'], ['id' => '2', 'name' => 'Café'], ['id' => '3', 'name' => 'Hario']],
            $rows
        );
        $this->assertSame([basename($target)], $this->filesIn($this->dir . '/out'));
    }

    public function testAFailedExportRemovesTheFoldersItCreated(): void
    {
        mkdir($this->dir . '/kept');
        foreach (['new/deeper/keys.xml', 'kept/new/keys.xml'] as $target) {
            try {
                $this->export(sprintf('SELECT * FROM json(keys.json) INTO xml(%s)', $target));
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertDirectoryDoesNotExist($this->dir . '/new');
        $this->assertDirectoryDoesNotExist($this->dir . '/kept/new');
        $this->assertDirectoryExists($this->dir . '/kept');
    }

    public function testTheTargetAppearsOnlyOnceTheWriterIsClosed(): void
    {
        $target = $this->dir . '/out/ids.csv';
        $seen = [];
        $results = new class ([['id' => 1], ['id' => 2]], $target, $seen) extends InMemory {
            /**
             * @param list<array<string, int>> $rows
             * @param list<bool> $seen
             */
            public function __construct(private readonly array $rows, private readonly string $target, private array &$seen)
            {
                parent::__construct($rows);
            }

            public function getIterator(): \Traversable
            {
                foreach ($this->rows as $row) {
                    clearstatcache();
                    $this->seen[] = file_exists($this->target);
                    yield $row;
                }
            }
        };

        $into = $results->into(new FileQuery(sprintf('csv(%s)', $target)));

        $this->assertSame([false, false], $seen);
        $this->assertSame("id\n1\n2\n", file_get_contents($target));
        $this->assertInstanceOf(FileQuery::class, $into);
        $this->assertSame($target, $into->file);
        $this->assertSame(['ids.csv'], $this->filesIn($this->dir . '/out'));
    }

    public function testAnExistingTargetIsNotReplaced(): void
    {
        mkdir($this->dir . '/out');
        file_put_contents($this->dir . '/out/keys.xml', 'existing');
        try {
            $this->export('SELECT id FROM json(keys.json) INTO xml(out/keys.xml)');
            $this->fail('Expected FileAlreadyExistsException');
        } catch (FileAlreadyExistsException) {
        }
        $this->assertSame('existing', file_get_contents($this->dir . '/out/keys.xml'));
        $this->assertSame(['keys.xml'], $this->filesIn($this->dir . '/out'));
    }

    private function export(string $sql): void
    {
        $query = Provider::compile($sql, $this->dir)->toQuery();
        $into = $query->getInto();
        $this->assertInstanceOf(FileQuery::class, $into);
        $query->execute()->into($into);
    }

    /**
     * Every entry of a folder, hidden files included.
     *
     * @return list<string>
     */
    private function filesIn(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
            $this->remove($path . '/' . $item);
        }
        rmdir($path);
    }
}
