<?php

namespace Results;

use FQL\Exception\FileAlreadyExistsException;
use FQL\Exception\InvalidArgumentException;
use FQL\Exception\QueryLogicException;
use FQL\Exception\UnableOpenFileException;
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
     * @return iterable<string, array{string, string, string}>
     */
    public static function textFormats(): iterable
    {
        yield 'ndjson' => ['ndjson', 'out/cafes.ndjson', 'Cannot write row 2 as JSON: Malformed UTF-8'];
        yield 'json' => ['json', 'out/cafes.json', 'Cannot write the rows as JSON: Malformed UTF-8'];
        yield 'xml' => ['xml', 'out/cafes.xml', 'Cannot write XML: the text of <name> is not valid UTF-8'];
    }

    #[DataProvider('textFormats')]
    public function testARowThatIsNotUtf8FailsTheWholeExport(string $format, string $target, string $message): void
    {
        mkdir($this->dir . '/out');
        try {
            $this->export(sprintf('SELECT id, name FROM csv(cafes.csv) INTO %s(%s)', $format, $target));
            $this->fail('Expected UnexpectedValueException');
        } catch (UnexpectedValueException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->dir . '/' . $target);
        $this->assertSame([], $this->filesIn($this->dir . '/out'));

        // With the encoding of the file every row is written, and reads back.
        $written = $this->export(
            sprintf('SELECT id, name FROM csv(cafes.csv, "windows-1250") INTO %s(%s)', $format, $target)
        );
        $rows = iterator_to_array(
            Provider::compile(sprintf('SELECT id, name FROM %s', $written), $this->dir)->toQuery()->execute()->fetchAll(),
            false
        );
        $this->assertSame(
            [['id' => '1', 'name' => 'Lelit'], ['id' => '2', 'name' => 'Café'], ['id' => '3', 'name' => 'Hario']],
            $rows
        );
        $this->assertSame([basename($target)], $this->filesIn($this->dir . '/out'));
    }

    public function testConcurrentExportsToOneTargetKeepTheOneThatFinishedFirst(): void
    {
        // While the first export reads its rows, a second one writes the same target.
        $target = $this->dir . '/out/ids.csv';
        $first = new class ([['id' => 1], ['id' => 2]], $target) extends InMemory {
            /**
             * @param list<array<string, int>> $rows
             */
            public function __construct(private readonly array $rows, private readonly string $target)
            {
                parent::__construct($rows);
            }

            public function getIterator(): \Traversable
            {
                foreach ($this->rows as $i => $row) {
                    if ($i === 1) {
                        (new InMemory([['id' => 'second']]))->into(new FileQuery(sprintf('csv(%s)', $this->target)));
                    }
                    yield $row;
                }
            }
        };

        try {
            $first->into(new FileQuery(sprintf('csv(%s)', $target)));
            $this->fail('Expected FileAlreadyExistsException');
        } catch (FileAlreadyExistsException) {
        }
        $this->assertSame("id\nsecond\n", file_get_contents($target));
        $this->assertSame(['ids.csv'], $this->filesIn($this->dir . '/out'));
    }

    public function testWithoutLinkTheExportFailsAndLeavesNothing(): void
    {
        // link() is the only way the target is created without replacing a file that
        // appears meanwhile; without it nothing is written.
        mkdir($this->dir . '/kept');
        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        $this->assertIsString($autoload);
        $script = $this->dir . '/no-link.php';
        file_put_contents($script, '<?php
require ' . var_export($autoload, true) . ';
$report = [];
foreach (["new/deeper/ids.csv", "kept/ids.csv"] as $target) {
    try {
        (new \FQL\Results\InMemory([["id" => 1]]))->into(sprintf("csv(%s/%s)", ' . var_export($this->dir, true) . ', $target));
        $report[] = "written";
    } catch (\Throwable $e) {
        $report[] = get_class($e) . ": " . $e->getMessage();
    }
}
echo json_encode($report, JSON_UNESCAPED_SLASHES);
');
        $output = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' -d disable_functions=link ' . escapeshellarg($script) . ' 2>&1',
            $output,
            $exitCode
        );
        $this->assertSame(0, $exitCode, implode("\n", $output));
        $report = json_decode(implode("\n", $output), true);
        $this->assertIsArray($report, implode("\n", $output));
        $this->assertCount(2, $report);
        foreach ($report as $line) {
            $this->assertIsString($line);
            $this->assertStringStartsWith(UnableOpenFileException::class . ': ', $line);
            $this->assertStringContainsString('link()', $line);
        }
        $this->assertDirectoryDoesNotExist($this->dir . '/new');
        $this->assertSame([], $this->filesIn($this->dir . '/kept'));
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

    /**
     * @return FileQuery the written file, as into() returns it
     */
    private function export(string $sql): FileQuery
    {
        $query = Provider::compile($sql, $this->dir)->toQuery();
        $into = $query->getInto();
        $this->assertInstanceOf(FileQuery::class, $into);
        $written = $query->execute()->into($into);
        $this->assertInstanceOf(FileQuery::class, $written);
        return $written;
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
