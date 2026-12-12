<?php

namespace Functions;

use FQL\Functions\Aggregate\Count;
use FQL\Functions\Core\ScalarFunction;
use FQL\Functions\FunctionRegistry;
use FQL\Functions\String\Lower;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The cache is a JSON file, never code: a file of the PHP format of 3.10.0
 * and older is not run, invalid data means a build from the neon sources, a
 * cache file is read only when it is a regular file of the current user that
 * nobody else may write, it is written atomically, and the system temp
 * fallback is a private folder.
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

    public function testCacheIsJsonAndIsReadBack(): void
    {
        $this->assertTrue(FunctionRegistry::has('LOWER'));
        $cacheFile = $this->cacheFile();
        clearstatcache();
        $this->assertTrue(is_file($cacheFile));
        $this->assertFalse(is_link($cacheFile));
        $this->assertSame(0, fileperms($cacheFile) & 0022);
        // The temporary file was renamed, nothing else is left in the folder.
        $this->assertSame([$cacheFile], glob($this->tmpDir . '/{,.}[!.]*', GLOB_BRACE));

        $payload = $this->readPayload();
        $this->assertSame(3, $payload['version']);
        $this->assertSame([$this->builtinNeon()], $payload['sources']);
        $this->assertSame(Lower::class, $payload['scalar']['LOWER']);
        $this->assertSame(Count::class, $payload['aggregate']['COUNT']);

        // A fresh cache file of the current user is what the next bootstrap reads.
        $payload['scalar']['CACHE_ONLY'] = CacheTestFunction::class;
        $this->writePayload($payload);
        $this->newProcess();
        $this->assertSame(CacheTestFunction::class, FunctionRegistry::getScalar('CACHE_ONLY'));
        $this->assertSame(Count::class, FunctionRegistry::getAggregate('COUNT'));
    }

    public function testCacheFileOfThePhpFormatIsNotRun(): void
    {
        // The name of 3.10.0 and older, and the new name with PHP code in it.
        $this->plantPhp($this->tmpDir . '/fiquela-functions.compiled.php');
        $this->plantPhp($this->cacheFile());

        $hasLower = FunctionRegistry::has('LOWER');
        $this->assertArrayNotHasKey(self::MARKER, $GLOBALS, 'The planted cache ran');
        $this->assertTrue($hasLower);
        $this->assertFalse(FunctionRegistry::has('PLANTED'));
        // The registry was built from the neon sources and wrote a JSON cache.
        $this->assertSame(Lower::class, $this->readPayload()['scalar']['LOWER']);
        $this->assertStringNotContainsString(self::MARKER, (string) file_get_contents($this->cacheFile()));
    }

    /**
     * @return iterable<string, array{\Closure(array<string, mixed>): (array<string, mixed>|string)}>
     */
    public static function invalidCacheProvider(): iterable
    {
        yield 'not JSON' => [fn (array $payload): string => '{"version": 3, "scalar": '];
        yield 'not an object' => [fn (array $payload): string => '"FQL\\\\Functions\\\\String\\\\Lower"'];
        yield 'too deep' => [fn (array $payload): array => ['nested' => [[[['x']]]]] + $payload];
        yield 'too large' => [fn (array $payload): string => str_pad(
            (string) json_encode($payload),
            1048577,
            ' '
        )];
        yield 'no version' => [function (array $payload): array {
            unset($payload['version']);
            return $payload;
        }];
        yield 'version 2' => [fn (array $payload): array => ['version' => 2] + $payload];
        yield 'version as text' => [fn (array $payload): array => ['version' => '3'] + $payload];
        yield 'other sources' => [fn (array $payload): array => ['sources' => ['/some/other.neon']] + $payload];
        yield 'no sources' => [function (array $payload): array {
            unset($payload['sources']);
            return $payload;
        }];
        yield 'no scalar map' => [function (array $payload): array {
            unset($payload['scalar']);
            return $payload;
        }];
        yield 'scalar map is text' => [fn (array $payload): array => ['scalar' => 'LOWER'] + $payload];
        yield 'aggregate map is a number' => [fn (array $payload): array => ['aggregate' => 1] + $payload];
        yield 'lower-case name' => [
            fn (array $payload): array => self::withScalar($payload, 'cache_only', CacheTestFunction::class),
        ];
        yield 'empty name' => [fn (array $payload): array => self::withScalar($payload, '', CacheTestFunction::class)];
        yield 'numeric name' => [fn (array $payload): array => self::withScalar($payload, '7', CacheTestFunction::class)];
        yield 'class is a number' => [fn (array $payload): array => self::withScalar($payload, 'CACHE_ONLY', 7)];
        yield 'class is a list' => [fn (array $payload): array => self::withScalar($payload, 'CACHE_ONLY', ['x'])];
        yield 'class is code' => [
            fn (array $payload): array => self::withScalar($payload, 'CACHE_ONLY', 'Foo;system("id")'),
        ];
        yield 'class with a leading backslash' => [
            fn (array $payload): array => self::withScalar($payload, 'CACHE_ONLY', '\\' . CacheTestFunction::class),
        ];
        yield 'class is empty' => [fn (array $payload): array => self::withScalar($payload, 'CACHE_ONLY', '')];
        yield 'name in both maps' => [function (array $payload): array {
            $payload['aggregate']['LOWER'] = Count::class;
            return $payload;
        }];
    }

    /**
     * @param \Closure(array<string, mixed>): (array<string, mixed>|string) $corrupt
     */
    #[DataProvider('invalidCacheProvider')]
    public function testInvalidCacheIsRebuiltFromTheNeonSources(\Closure $corrupt): void
    {
        FunctionRegistry::has('LOWER');
        $valid = $this->readPayload();
        $valid['scalar']['LOWER'] = CacheTestFunction::class;
        $this->writePayload($corrupt($valid));

        $this->newProcess();
        $this->assertSame(Lower::class, FunctionRegistry::getScalar('LOWER'));
        $this->assertSame(Count::class, FunctionRegistry::getAggregate('COUNT'));
        $this->assertFalse(FunctionRegistry::has('CACHE_ONLY'));
        // ... and the rebuilt cache is valid again.
        $rebuilt = $this->readPayload();
        $this->assertSame(3, $rebuilt['version']);
        $this->assertSame(Lower::class, $rebuilt['scalar']['LOWER']);
    }

    public function testCacheFileWritableByOthersIsNotRead(): void
    {
        FunctionRegistry::has('LOWER');
        $payload = $this->readPayload();
        $payload['scalar']['CACHE_ONLY'] = CacheTestFunction::class;
        $this->writePayload($payload);
        chmod($this->cacheFile(), 0666);

        $this->newProcess();
        $this->assertFalse(FunctionRegistry::has('CACHE_ONLY'));
        $this->assertTrue(FunctionRegistry::has('LOWER'));

        // The rebuilt registry replaced the file with one only its owner writes.
        clearstatcache();
        $this->assertSame(0, fileperms($this->cacheFile()) & 0022);
        $this->assertArrayNotHasKey('CACHE_ONLY', $this->readPayload()['scalar']);
    }

    public function testSymlinkedCacheFileIsNotReadNorWrittenThrough(): void
    {
        FunctionRegistry::has('LOWER');
        $payload = $this->readPayload();
        $payload['scalar']['CACHE_ONLY'] = CacheTestFunction::class;
        $targetDir = $this->tmpDir . '-target';
        mkdir($targetDir, 0755);
        $this->cleanup[] = $targetDir;
        $target = $targetDir . '/planted.json';
        file_put_contents($target, json_encode($payload));
        touch($target, time() + 3600);
        $planted = (string) file_get_contents($target);
        unlink($this->cacheFile());
        symlink($target, $this->cacheFile());

        $this->newProcess();
        $this->assertFalse(FunctionRegistry::has('CACHE_ONLY'));
        $this->assertTrue(FunctionRegistry::has('LOWER'));

        // The new cache replaced the link, the file it pointed to is untouched.
        clearstatcache();
        $this->assertFalse(is_link($this->cacheFile()));
        $this->assertTrue(is_file($this->cacheFile()));
        $this->assertSame($planted, file_get_contents($target));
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
        return $this->tmpDir . '/fiquela-functions.cache.json';
    }

    private function newProcess(): void
    {
        FunctionRegistry::reset();
        FunctionRegistry::setCacheDir($this->tmpDir);
    }

    private function builtinNeon(): string
    {
        $file = (new \ReflectionClass(FunctionRegistry::class))->getFileName();
        $this->assertIsString($file);
        return dirname($file) . '/functions.neon';
    }

    /**
     * @return array<string, mixed>
     */
    private function readPayload(): array
    {
        $payload = json_decode((string) file_get_contents($this->cacheFile()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /**
     * Writes the cache as its owner would, newer than the neon sources.
     *
     * @param array<string, mixed>|string $payload
     */
    private function writePayload(array|string $payload): void
    {
        $content = is_string($payload) ? $payload : (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        file_put_contents($this->cacheFile(), $content);
        chmod($this->cacheFile(), 0644);
        touch($this->cacheFile(), time() + 3600);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function withScalar(array $payload, string $name, mixed $class): array
    {
        /** @var array<string, mixed> $scalar */
        $scalar = $payload['scalar'];
        $scalar[$name] = $class;
        $payload['scalar'] = $scalar;
        return $payload;
    }

    /**
     * A cache file the 3.10.0 registry would include: fresh, of its version
     * and sources, of the current user, with code that runs when included.
     */
    private function plantPhp(string $path): void
    {
        $payload = [
            'version' => 2,
            'scalar' => ['PLANTED' => CacheTestFunction::class],
            'aggregate' => [],
            'sources' => [$this->builtinNeon()],
        ];
        file_put_contents(
            $path,
            "<?php\n\n\$GLOBALS['" . self::MARKER . "'] = true;\n\nreturn " . var_export($payload, true) . ";\n"
        );
        chmod($path, 0644);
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
