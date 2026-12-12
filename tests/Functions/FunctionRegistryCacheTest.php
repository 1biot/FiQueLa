<?php

namespace Functions;

use FQL\Functions\Core\ScalarFunction;
use FQL\Functions\FunctionRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The compiled cache is PHP code run with `include`, so the registry loads
 * only a regular file of the current user that nobody else may write, writes
 * it atomically, and keeps its system temp fallback in a private folder.
 */
final class FunctionRegistryCacheTest extends TestCase
{
    private const MARKER = 'fql_planted_cache_ran';

    private string $tmpDir;

    /** @var string[] */
    private array $cleanup = [];

    protected function setUp(): void
    {
        unset($GLOBALS[self::MARKER]);
        $this->tmpDir = sys_get_temp_dir() . '/fql-reg-cache-' . uniqid();
        mkdir($this->tmpDir, 0755, true);
        $this->cleanup[] = $this->tmpDir;
        FunctionRegistry::reset();
        FunctionRegistry::setCacheDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        FunctionRegistry::reset();
        unset($GLOBALS[self::MARKER]);
        foreach (array_reverse($this->cleanup) as $path) {
            $this->remove($path);
        }
    }

    public function testCacheFileWritableByOthersIsNotIncluded(): void
    {
        $cacheFile = $this->cacheFile();
        $this->plant($cacheFile);
        chmod($cacheFile, 0666);

        $hasLower = FunctionRegistry::has('LOWER');
        $this->assertArrayNotHasKey(self::MARKER, $GLOBALS, 'The planted cache ran');
        $this->assertTrue($hasLower);
        $this->assertFalse(FunctionRegistry::has('PLANTED'));

        // The rebuilt registry replaced the file with one only its owner writes.
        clearstatcache();
        $this->assertSame(0, fileperms($cacheFile) & 0022);
        $this->assertStringNotContainsString(self::MARKER, (string) file_get_contents($cacheFile));
    }

    public function testSymlinkedCacheFileIsNotIncludedNorWrittenThrough(): void
    {
        $targetDir = $this->tmpDir . '-target';
        mkdir($targetDir, 0755);
        $this->cleanup[] = $targetDir;
        $target = $targetDir . '/planted.php';
        $this->plant($target);
        $planted = (string) file_get_contents($target);
        symlink($target, $this->cacheFile());

        $hasLower = FunctionRegistry::has('LOWER');
        $this->assertArrayNotHasKey(self::MARKER, $GLOBALS, 'The planted cache ran');
        $this->assertTrue($hasLower);
        $this->assertFalse(FunctionRegistry::has('PLANTED'));

        // The new cache replaced the link, the file it pointed to is untouched.
        clearstatcache();
        $this->assertFalse(is_link($this->cacheFile()));
        $this->assertTrue(is_file($this->cacheFile()));
        $this->assertSame($planted, file_get_contents($target));
    }

    public function testCacheOfTheCurrentUserIsReadBack(): void
    {
        $this->assertTrue(FunctionRegistry::has('LOWER'));
        $cacheFile = $this->cacheFile();
        clearstatcache();
        $this->assertTrue(is_file($cacheFile));
        $this->assertFalse(is_link($cacheFile));
        $this->assertSame(0, fileperms($cacheFile) & 0022);
        // The temporary file was renamed, nothing else is left in the folder.
        $this->assertSame([$cacheFile], glob($this->tmpDir . '/{,.}[!.]*', GLOB_BRACE));

        // A fresh cache file of the current user is what the next bootstrap reads.
        $payload = include $cacheFile;
        $this->assertIsArray($payload);
        $payload['scalar']['CACHE_ONLY'] = CacheTestFunction::class;
        file_put_contents($cacheFile, "<?php\n\nreturn " . var_export($payload, true) . ";\n");
        chmod($cacheFile, 0644);
        touch($cacheFile, time() + 3600);

        FunctionRegistry::reset();
        FunctionRegistry::setCacheDir($this->tmpDir);
        $this->assertSame(CacheTestFunction::class, FunctionRegistry::getScalar('CACHE_ONLY'));
    }

    public function testTempFallbackFolderIsCreatedPrivate(): void
    {
        $uid = $this->requireEffectiveUid();

        $dir = $this->userTempDir($this->tmpDir);

        $expected = $this->tmpDir . DIRECTORY_SEPARATOR . 'fiquela-' . $uid;
        $this->assertSame($expected, $dir);
        clearstatcache();
        $this->assertTrue(is_dir($expected));
        $this->assertSame(0700, fileperms($expected) & 0777);
        // An existing private folder is reused.
        $this->assertSame($expected, $this->userTempDir($this->tmpDir));
    }

    public function testTempFallbackFolderWritableByOthersIsNotUsed(): void
    {
        $uid = $this->requireEffectiveUid();
        $dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'fiquela-' . $uid;
        mkdir($dir);
        chmod($dir, 0777);

        $this->assertNull($this->userTempDir($this->tmpDir));
        clearstatcache();
        $this->assertSame(0777, fileperms($dir) & 0777, 'The folder of someone else is left as it is');
    }

    public function testTempFallbackFolderThatIsSymlinkIsNotUsed(): void
    {
        $uid = $this->requireEffectiveUid();
        $elsewhere = $this->tmpDir . '-elsewhere';
        mkdir($elsewhere, 0700);
        $this->cleanup[] = $elsewhere;
        symlink($elsewhere, $this->tmpDir . DIRECTORY_SEPARATOR . 'fiquela-' . $uid);

        $this->assertNull($this->userTempDir($this->tmpDir));
    }

    public function testTempFallbackPathThatIsFileIsNotUsed(): void
    {
        $uid = $this->requireEffectiveUid();
        touch($this->tmpDir . DIRECTORY_SEPARATOR . 'fiquela-' . $uid);

        $this->assertNull($this->userTempDir($this->tmpDir));
    }

    private function cacheFile(): string
    {
        return $this->tmpDir . '/fiquela-functions.compiled.php';
    }

    /**
     * A cache file the 3.10.0 registry accepts: fresh, of the current
     * version and sources, with code that runs when it is included.
     */
    private function plant(string $path): void
    {
        $file = (new \ReflectionClass(FunctionRegistry::class))->getFileName();
        $this->assertIsString($file);
        $payload = [
            'version' => 2,
            'scalar' => ['PLANTED' => CacheTestFunction::class],
            'aggregate' => [],
            'sources' => [dirname($file) . '/functions.neon'],
        ];
        file_put_contents(
            $path,
            "<?php\n\n\$GLOBALS['" . self::MARKER . "'] = true;\n\nreturn " . var_export($payload, true) . ";\n"
        );
        touch($path, time() + 3600);
    }

    private function requireEffectiveUid(): int
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid')) {
            $this->markTestSkipped('The temp fallback needs ext-posix and is skipped on Windows');
        }
        return posix_geteuid();
    }

    private function userTempDir(string $base): ?string
    {
        $method = new \ReflectionMethod(FunctionRegistry::class, 'userTempDir');
        /** @var string|null $dir */
        $dir = $method->invoke(null, $base);
        return $dir;
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        @chmod($path, 0700);
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . DIRECTORY_SEPARATOR . $entry);
            }
        }
        @rmdir($path);
    }
}

/** @internal */
final class CacheTestFunction implements ScalarFunction
{
    public static function name(): string
    {
        return 'CACHE_TEST';
    }

    public static function execute(mixed $value): string
    {
        return (string) $value;
    }
}
