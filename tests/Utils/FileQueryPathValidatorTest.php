<?php

namespace Utils;

use FQL\Exception\InvalidFormatException;
use FQL\Exception\PathNotFoundException;
use FQL\Exception\PathOutsideBaseException;
use FQL\Query\FileQuery;
use FQL\Utils\FileQueryPathValidator;
use PHPUnit\Framework\TestCase;

class FileQueryPathValidatorTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/fiquela-path-validator-' . uniqid();
        mkdir($this->basePath . '/input', 0775, true);
        file_put_contents($this->basePath . '/input/data.json', '{"a":1}');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function localPaths(): iterable
    {
        yield 'a path' => ['out/data.csv', 'out/data.csv'];
        yield 'a one-letter scheme is a path' => ['C://out/data.csv', 'C://out/data.csv'];
        yield 'file:///' => ['file:///out/data.csv', '/out/data.csv'];
        yield 'FILE:///' => ['FILE:///out/data.csv', '/out/data.csv'];
        yield 'file:////' => ['file:////out//data.csv', '/out//data.csv'];
        yield 'file://localhost/' => ['file://localhost/out/data.csv', '/out/data.csv'];
        yield 'file://LocalHost/' => ['file://LocalHost/out/data.csv', '/out/data.csv'];
        yield 'file://localhost//' => ['file://localhost//out/data.csv', '/out/data.csv'];
        yield 'another host' => ['file://server/out/data.csv', null];
        yield 'localhost followed by more' => ['file://localhostx/out/data.csv', null];
        yield 'php://output' => ['php://output', null];
        yield 'a stream wrapper' => ['s3://bucket/data.csv', null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('localPaths')]
    public function testLocalPath(string $file, ?string $expected): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Paths of a Unix file system');
        }
        $this->assertSame($expected, FileQueryPathValidator::localPath($file));
    }

    public function testLocalPathIsTheFilePhpOpensForAFileUrl(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Paths of a Unix file system');
        }
        $file = (string) realpath($this->basePath . '/input/data.json');
        foreach (['file://', 'file:///', 'file://localhost', 'file://LOCALHOST/', 'file://server'] as $prefix) {
            $url = $prefix . $file;
            $opened = @file_get_contents($url);
            $path = FileQueryPathValidator::localPath($url);
            if ($opened === false) {
                $this->assertNull($path, $url);
                continue;
            }
            $this->assertSame($file, $path, $url);
        }
    }

    public function testValidateExistingFileResolvesCanonicalPath(): void
    {
        $fileQuery = new FileQuery('json(input/data.json)');

        $validated = FileQueryPathValidator::validate($fileQuery, $this->basePath);

        $this->assertSame(realpath($this->basePath . '/input/data.json'), $validated->file);
    }

    public function testValidateTargetFileAllowsNonExistingPathWhenMustExistFalse(): void
    {
        $fileQuery = new FileQuery('csv(exports/out.csv)');

        $validated = FileQueryPathValidator::validate($fileQuery, $this->basePath, false);

        $expected = rtrim((string) realpath($this->basePath), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'exports'
            . DIRECTORY_SEPARATOR
            . 'out.csv';
        $this->assertSame($expected, $validated->file);
    }

    public function testValidateRejectsTraversalOutsideBasePath(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage('Invalid path of file');

        $fileQuery = new FileQuery('csv(../escape.csv)');
        FileQueryPathValidator::validate($fileQuery, $this->basePath, false);
    }

    public function testValidateThrowsForInvalidBasePath(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage('Invalid path of file');

        $fileQuery = new FileQuery('json(input/data.json)');
        FileQueryPathValidator::validate($fileQuery, $this->basePath . '/missing-base');
    }

    public function testWindowsLikePathsAreResolvedForWriting(): void
    {
        $method = new \ReflectionMethod(FileQueryPathValidator::class, 'resolveForWriting');

        /** @var string $normalized */
        $normalized = $method->invoke(null, 'c:\\tmp\\folder\\..\\output\\file.csv');

        // A drive letter with a backslash is an absolute path, as with a slash.
        $this->assertSame('C:' . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'output' . DIRECTORY_SEPARATOR . 'file.csv', $normalized);
        $this->assertSame($normalized, $method->invoke(null, 'c:/tmp/folder/../output/file.csv'));
        $this->assertSame('C:' . DIRECTORY_SEPARATOR . 'file.csv', $method->invoke(null, 'C:\\..\\file.csv'));
    }

    public function testAbsoluteSourceInsideTheBaseResolves(): void
    {
        $fileQuery = new FileQuery(sprintf('json(%s/input/data.json)', $this->basePath));

        $validated = FileQueryPathValidator::validate($fileQuery, $this->basePath);

        $this->assertSame(realpath($this->basePath . '/input/data.json'), $validated->file);
        // Written with the resolved base, or with `..` back into it.
        $resolved = (string) realpath($this->basePath);
        $this->assertSame($validated->file, FileQueryPathValidator::validate(
            new FileQuery(sprintf('json(%s/input/data.json)', $resolved)),
            $this->basePath
        )->file);
        $this->assertSame($validated->file, FileQueryPathValidator::validate(
            new FileQuery(sprintf('json(%s/input/../input/data.json)', $this->basePath)),
            $this->basePath
        )->file);
    }

    public function testAbsoluteSourceOutsideTheBaseIsOutside(): void
    {
        $outside = $this->basePath . '-outside';
        mkdir($outside);
        file_put_contents($outside . '/data.json', '{}');
        try {
            $this->expectException(PathOutsideBaseException::class);
            FileQueryPathValidator::validate(new FileQuery(sprintf('json(%s/data.json)', $outside)), $this->basePath);
        } finally {
            $this->removeDirectory($outside);
        }
    }

    public function testMissingAbsoluteSourceOutsideTheBaseIsOutside(): void
    {
        $this->expectException(PathOutsideBaseException::class);
        FileQueryPathValidator::validate(new FileQuery('json(/fiquela-nowhere/data.json)'), $this->basePath);
    }

    public function testMissingAbsoluteSourceInsideTheBaseIsNotFound(): void
    {
        $this->expectException(PathNotFoundException::class);
        FileQueryPathValidator::validate(
            new FileQuery(sprintf('json(%s/input/missing.json)', $this->basePath)),
            $this->basePath
        );
    }

    public function testAbsoluteTargetInsideTheBaseIsWrittenWhereItPoints(): void
    {
        $fileQuery = new FileQuery(sprintf('csv(%s/exports/out.csv)', $this->basePath));

        $validated = FileQueryPathValidator::validate($fileQuery, $this->basePath, false);

        $expected = realpath($this->basePath) . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'out.csv';
        $this->assertSame($expected, $validated->file);
    }

    public function testAbsoluteTargetOutsideTheBaseIsOutside(): void
    {
        $this->expectException(PathOutsideBaseException::class);
        FileQueryPathValidator::validate(
            new FileQuery(sprintf('csv(%s-elsewhere/out.csv)', $this->basePath)),
            $this->basePath,
            false
        );
    }

    public function testAbsolutePathsThroughASymlinkedBase(): void
    {
        $link = $this->basePath . '-link';
        symlink($this->basePath, $link);
        try {
            $real = (string) realpath($this->basePath);
            $data = $real . DIRECTORY_SEPARATOR . 'input' . DIRECTORY_SEPARATOR . 'data.json';
            $target = $real . DIRECTORY_SEPARATOR . 'out' . DIRECTORY_SEPARATOR . 'x.csv';

            // The base is the link, the paths are written through the real folder.
            $this->assertSame($data, FileQueryPathValidator::validate(new FileQuery(sprintf('json(%s)', $data)), $link)->file);
            $this->assertSame(
                $target,
                FileQueryPathValidator::validate(new FileQuery(sprintf('csv(%s/out/x.csv)', $real)), $link, false)->file
            );

            // The base is the real folder, the paths are written through the link.
            $this->assertSame(
                $data,
                FileQueryPathValidator::validate(new FileQuery(sprintf('json(%s/input/data.json)', $link)), $real)->file
            );
            $this->assertSame(
                $target,
                FileQueryPathValidator::validate(new FileQuery(sprintf('csv(%s/out/x.csv)', $link)), $real, false)->file
            );
        } finally {
            unlink($link);
        }
    }

    public function testDotDotAfterASymlinkIsResolvedByTheFileSystem(): void
    {
        // base/shortcut -> base/current/products, two files named data.json.
        mkdir($this->basePath . '/current/products', 0775, true);
        file_put_contents($this->basePath . '/current/data.json', '{"file":"current"}');
        file_put_contents($this->basePath . '/data.json', '{"file":"base"}');
        symlink($this->basePath . '/current/products', $this->basePath . '/shortcut');
        $real = (string) realpath($this->basePath);
        $current = $real . DIRECTORY_SEPARATOR . 'current';

        foreach ([$this->basePath . '/shortcut/../data.json', 'shortcut/../data.json'] as $path) {
            $validated = FileQueryPathValidator::validate(new FileQuery(sprintf('json(%s)', $path)), $this->basePath);
            $this->assertSame($current . DIRECTORY_SEPARATOR . 'data.json', $validated->file, $path);
            $this->assertSame('{"file":"current"}', file_get_contents((string) $validated->file));
        }

        // A new target: the nearest existing folder resolved, the rest appended.
        $this->assertSame(
            implode(DIRECTORY_SEPARATOR, [$current, 'new', 'out.csv']),
            FileQueryPathValidator::validate(
                new FileQuery(sprintf('csv(%s/shortcut/../new/out.csv)', $this->basePath)),
                $this->basePath,
                false
            )->file
        );
        $this->assertSame(
            implode(DIRECTORY_SEPARATOR, [$current, 'products', 'out.csv']),
            FileQueryPathValidator::validate(new FileQuery('csv(shortcut/new/../out.csv)'), $this->basePath, false)->file
        );
        // A missing file there is not found, not outside.
        $this->expectException(PathNotFoundException::class);
        FileQueryPathValidator::validate(new FileQuery('json(shortcut/../missing.json)'), $this->basePath);
    }

    public function testTargetThatIsASymlinkToAMissingFileOutsideIsOutside(): void
    {
        // Writing to base/out.csv would create the file the link points to.
        $outside = $this->basePath . '-outside';
        mkdir($outside);
        symlink($outside . '/escaped.csv', $this->basePath . '/out.csv');
        try {
            FileQueryPathValidator::validate(new FileQuery('csv(out.csv)'), $this->basePath, false);
            $this->fail('Expected PathOutsideBaseException');
        } catch (PathOutsideBaseException) {
            $this->assertFileDoesNotExist($outside . '/escaped.csv');
        } finally {
            $this->removeDirectory($outside);
        }
    }

    public function testTargetUnderASymlinkToAMissingFolderOutsideIsOutside(): void
    {
        symlink($this->basePath . '-missing/dir', $this->basePath . '/away');
        $this->expectException(PathOutsideBaseException::class);
        FileQueryPathValidator::validate(new FileQuery('csv(away/sub/out.csv)'), $this->basePath, false);
    }

    public function testSourceThatIsASymlinkToAMissingFileOutsideIsOutside(): void
    {
        symlink($this->basePath . '-missing/data.json', $this->basePath . '/gone.json');
        $this->expectException(PathOutsideBaseException::class);
        FileQueryPathValidator::validate(new FileQuery('json(gone.json)'), $this->basePath);
    }

    public function testTargetThatIsASymlinkToAMissingFileInsideIsWhereItPoints(): void
    {
        // Relative and absolute link targets, the second through another link.
        symlink('input/later.csv', $this->basePath . '/later.csv');
        symlink($this->basePath . '/later.csv', $this->basePath . '/chain.csv');
        $expected = implode(DIRECTORY_SEPARATOR, [realpath($this->basePath), 'input', 'later.csv']);

        foreach (['later.csv', 'chain.csv'] as $file) {
            $validated = FileQueryPathValidator::validate(new FileQuery(sprintf('csv(%s)', $file)), $this->basePath, false);
            $this->assertSame($expected, $validated->file, $file);
        }
        // A missing source there is not found, not outside.
        $this->expectException(PathNotFoundException::class);
        FileQueryPathValidator::validate(new FileQuery('json(later.csv)'), $this->basePath);
    }

    public function testExistingFoldersReachedAfterDotDotAreResolved(): void
    {
        // base/away -> outside; missing/../away is base/away once `..` is done.
        $outside = $this->basePath . '-outside';
        mkdir($outside);
        symlink($outside, $this->basePath . '/away');
        symlink($this->basePath . '/input', $this->basePath . '/in');
        try {
            $this->assertSame(
                implode(DIRECTORY_SEPARATOR, [realpath($this->basePath), 'input', 'x', 'out.csv']),
                FileQueryPathValidator::validate(new FileQuery('csv(missing/../in/x/out.csv)'), $this->basePath, false)->file
            );
            $this->expectException(PathOutsideBaseException::class);
            FileQueryPathValidator::validate(new FileQuery('csv(missing/../away/out.csv)'), $this->basePath, false);
        } finally {
            $this->removeDirectory($outside);
        }
    }

    public function testEachDotDotAppliesToThePathResolvedSoFar(): void
    {
        // base/linked -> base/input/deep: linked/.. is input, not the base.
        mkdir($this->basePath . '/input/deep');
        symlink($this->basePath . '/input/deep', $this->basePath . '/linked');
        $expected = implode(DIRECTORY_SEPARATOR, [realpath($this->basePath), 'input', 'out.csv']);
        foreach (['missing/../linked/../out.csv', 'linked/../out.csv', 'linked/../missing/../out.csv'] as $target) {
            $this->assertSame(
                $expected,
                FileQueryPathValidator::validate(new FileQuery('csv(' . $target . ')'), $this->basePath, false)->file,
                $target
            );
        }
    }

    public function testSymlinkLoopIsRefused(): void
    {
        symlink($this->basePath . '/b.csv', $this->basePath . '/a.csv');
        symlink($this->basePath . '/a.csv', $this->basePath . '/b.csv');
        try {
            FileQueryPathValidator::validate(new FileQuery('csv(a.csv)'), $this->basePath, false);
            $this->fail('Expected PathOutsideBaseException for the target');
        } catch (PathOutsideBaseException) {
        }
        $this->expectException(PathOutsideBaseException::class);
        FileQueryPathValidator::validate(new FileQuery('csv(b.csv)'), $this->basePath);
    }

    public function testRelativePathsAreJoinedToTheBaseAsBefore(): void
    {
        $base = $this->basePath . '/input';
        $this->assertSame(
            realpath($this->basePath . '/input/data.json'),
            FileQueryPathValidator::validate(new FileQuery('json(./data.json)'), $base)->file
        );
        $this->assertSame(
            realpath($this->basePath . '/input/data.json'),
            FileQueryPathValidator::validate(new FileQuery('json(../input/data.json)'), $base)->file
        );
        $this->expectException(PathOutsideBaseException::class);
        FileQueryPathValidator::validate(new FileQuery('json(../input/../../data.json)'), $base);
    }

    /**
     * @return array<string, array{string, string, string, bool}>
     */
    public static function windowsPaths(): array
    {
        $ds = DIRECTORY_SEPARATOR;
        return [
            'absolute inside' => ['C:\\base', 'C:\\base\\data\\a.json', "C:{$ds}base{$ds}data{$ds}a.json", true],
            'lower-case drive, slashes' => ['C:\\base', 'c:/base/a.json', "C:{$ds}base{$ds}a.json", true],
            'relative' => ['C:\\base', 'data\\a.json', "C:{$ds}base{$ds}data{$ds}a.json", true],
            'relative back out' => ['C:\\base', '..\\a.json', "C:{$ds}a.json", false],
            'other folder' => ['C:\\base', 'C:\\other\\a.json', "C:{$ds}other{$ds}a.json", false],
            'other drive' => ['C:\\base', 'D:\\base\\a.json', "D:{$ds}base{$ds}a.json", false],
            'prefix of the base' => ['C:\\base', 'C:\\base2\\a.json', "C:{$ds}base2{$ds}a.json", false],
        ];
    }

    /**
     * A path with a drive letter, none of it existing (as on Linux and macOS), is
     * resolved part by part like an INTO target.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('windowsPaths')]
    public function testWindowsPathsAgainstTheBase(string $base, string $file, string $requested, bool $inside): void
    {
        $normalize = new \ReflectionMethod(FileQueryPathValidator::class, 'resolveForWriting');
        $requestedPath = new \ReflectionMethod(FileQueryPathValidator::class, 'requestedPath');
        $within = new \ReflectionMethod(FileQueryPathValidator::class, 'isPathWithinBase');

        /** @var string $normalizedBase */
        $normalizedBase = $normalize->invoke(null, $base);
        /** @var string $written */
        $written = $requestedPath->invoke(null, $normalizedBase, $file);
        $path = $normalize->invoke(null, $written);

        $this->assertSame($requested, $path);
        $this->assertSame($inside, $within->invoke(null, $path, $normalizedBase));
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $itemPath = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($itemPath) && !is_link($itemPath)) {
                $this->removeDirectory($itemPath);
            } else {
                unlink($itemPath);
            }
        }

        rmdir($path);
    }
}
