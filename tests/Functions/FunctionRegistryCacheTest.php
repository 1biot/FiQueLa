<?php

namespace Functions;

use FQL\Functions\Aggregate\Count;
use FQL\Functions\Core\AggregateFunction;
use FQL\Functions\Core\ScalarFunction;
use FQL\Functions\FunctionRegistry;
use FQL\Functions\String\Lower;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The cache is a JSON file, never code: a file of the PHP format of 3.10.0
 * and older is not run, invalid data or a class that is not the function it
 * is registered as means a build from the neon sources, a cache file is read
 * only when it is a regular file of the current user that nobody else may
 * write (and not at all when that cannot be checked), it is written
 * atomically, and the system temp fallback is a private folder.
 */
final class FunctionRegistryCacheTest extends TestCase
{
    private const MARKER = 'fql_planted_cache_ran';

    private string $tmpDir;

    /** @var string[] */
    private array $cleanup = [];

    protected function setUp(): void
    {
        if ($this->name() !== 'testWithoutPosixTheCacheIsNeitherReadNorWritten') {
            $this->requireEffectiveUid();
        }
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
        $this->assertSame(4, $payload['version']);
        $this->assertSame([$this->builtinNeon()], $payload['sources']);
        $this->assertSame(Lower::class, $payload['functions']['LOWER']);
        $this->assertSame(Count::class, $payload['functions']['COUNT']);

        // A fresh cache file of the current user is what the next bootstrap reads.
        $payload['functions']['CACHE_TEST'] = CacheTestFunction::class;
        $this->writePayload($payload);
        $this->newProcess();
        $this->assertSame(CacheTestFunction::class, FunctionRegistry::getScalar('CACHE_TEST'));
        $this->assertSame(Count::class, FunctionRegistry::getAggregate('COUNT'));
    }

    public function testClassWrittenWithALeadingBackslashIsCachedAndTheCacheIsUsed(): void
    {
        $neon = $this->tmpDir . '/leading-backslash.neon';
        file_put_contents($neon, "scalar:\n    - \\" . CacheTestFunction::class . "\n");
        FunctionRegistry::loadConfig($neon);
        $this->assertSame(CacheTestFunction::class, FunctionRegistry::getScalar('CACHE_TEST'));
        $this->assertSame(CacheTestFunction::class, $this->readPayload()['functions']['CACHE_TEST']);

        // The next process reads the cache instead of writing it again.
        clearstatcache();
        $inode = fileinode($this->cacheFile());
        $this->newProcess();
        FunctionRegistry::loadConfig($neon);
        $this->assertSame(CacheTestFunction::class, FunctionRegistry::getScalar('CACHE_TEST'));
        clearstatcache();
        $this->assertSame($inode, fileinode($this->cacheFile()));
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
        $this->assertSame(Lower::class, $this->readPayload()['functions']['LOWER']);
        $this->assertStringNotContainsString(self::MARKER, (string) file_get_contents($this->cacheFile()));
    }

    /**
     * @return iterable<string, array{\Closure(array<string, mixed>): (array<string, mixed>|string)}>
     */
    public static function invalidCacheProvider(): iterable
    {
        yield 'not JSON' => [fn (array $payload): string => '{"version": 4, "functions": '];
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
        yield 'version as text' => [fn (array $payload): array => ['version' => '4'] + $payload];
        yield 'other sources' => [fn (array $payload): array => ['sources' => ['/some/other.neon']] + $payload];
        yield 'no sources' => [function (array $payload): array {
            unset($payload['sources']);
            return $payload;
        }];
        yield 'no function map' => [function (array $payload): array {
            unset($payload['functions']);
            return $payload;
        }];
        yield 'function map is text' => [fn (array $payload): array => ['functions' => 'LOWER'] + $payload];
        yield 'function map is a number' => [fn (array $payload): array => ['functions' => 1] + $payload];
        yield 'function map is a list' => [fn (array $payload): array => ['functions' => [Lower::class]] + $payload];
        yield 'lower-case name' => [
            fn (array $payload): array => self::withFunction($payload, 'cache_test', CacheTestFunction::class),
        ];
        yield 'empty name' => [fn (array $payload): array => self::withFunction($payload, '', CacheTestFunction::class)];
        yield 'numeric name' => [fn (array $payload): array => self::withFunction($payload, '7', CacheTestFunction::class)];
        yield 'class is a number' => [fn (array $payload): array => self::withFunction($payload, 'CACHE_TEST', 7)];
        yield 'class is a list' => [fn (array $payload): array => self::withFunction($payload, 'CACHE_TEST', ['x'])];
        yield 'class is code' => [
            fn (array $payload): array => self::withFunction($payload, 'CACHE_TEST', 'Foo;system("id")'),
        ];
        yield 'class with a leading backslash' => [
            fn (array $payload): array => self::withFunction($payload, 'CACHE_TEST', '\\' . CacheTestFunction::class),
        ];
        yield 'class is empty' => [fn (array $payload): array => self::withFunction($payload, 'CACHE_TEST', '')];
    }

    /**
     * @param \Closure(array<string, mixed>): (array<string, mixed>|string) $corrupt
     */
    #[DataProvider('invalidCacheProvider')]
    public function testInvalidCacheIsRebuiltFromTheNeonSources(\Closure $corrupt): void
    {
        FunctionRegistry::has('LOWER');
        $valid = $this->readPayload();
        // A valid cache would replace LOWER; every broken one falls back to the neon files.
        $valid['functions']['LOWER'] = CacheTestLower::class;
        $this->writePayload($corrupt($valid));

        $this->newProcess();
        $this->assertSame(Lower::class, FunctionRegistry::getScalar('LOWER'));
        $this->assertSame(Count::class, FunctionRegistry::getAggregate('COUNT'));
        $this->assertFalse(FunctionRegistry::has('CACHE_TEST'));
        // ... and the rebuilt cache is valid again.
        $rebuilt = $this->readPayload();
        $this->assertSame(4, $rebuilt['version']);
        $this->assertSame(Lower::class, $rebuilt['functions']['LOWER']);
    }

    public function testCacheOfVersion3IsRebuilt(): void
    {
        // The two maps of version 3, valid but for the order between them.
        FunctionRegistry::has('LOWER');
        $aggregates = FunctionRegistry::all()['aggregate'];
        $functions = $this->readPayload()['functions'];
        $this->assertIsArray($functions);
        $functions['LOWER'] = CacheTestLower::class;
        $this->writePayload([
            'version' => 3,
            'scalar' => array_diff_key($functions, $aggregates),
            'aggregate' => array_intersect_key($functions, $aggregates),
            'sources' => [$this->builtinNeon()],
        ]);

        $this->newProcess();
        $this->assertSame(Lower::class, FunctionRegistry::getScalar('LOWER'));
        $this->assertSame(Count::class, FunctionRegistry::getAggregate('COUNT'));
        $rebuilt = $this->readPayload();
        $this->assertSame(4, $rebuilt['version']);
        $this->assertArrayNotHasKey('scalar', $rebuilt);
        $this->assertSame(Lower::class, $rebuilt['functions']['LOWER']);
    }

    /**
     * @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>, string}>
     */
    public static function contractBreakingProvider(): iterable
    {
        yield 'class that does not exist' => [
            fn (array $payload): array => self::withFunction($payload, 'CACHE_TEST', 'Functions\\NoSuchFunction'),
            'CACHE_TEST',
        ];
        yield 'class that is not a function' => [
            fn (array $payload): array => self::withFunction($payload, 'CACHE_TEST', CacheTestNotAFunction::class),
            'CACHE_TEST',
        ];
        yield 'class of both kinds' => [
            fn (array $payload): array => self::withFunction($payload, 'CACHE_BOTH', CacheTestBothKinds::class),
            'CACHE_BOTH',
        ];
        yield 'name the class does not have' => [
            fn (array $payload): array => self::withFunction($payload, 'CACHE_OTHER', CacheTestFunction::class),
            'CACHE_OTHER',
        ];
        yield 'aggregate under the name of a scalar' => [
            fn (array $payload): array => self::withFunction($payload, 'UPPER', Count::class),
            'CACHE_TEST',
        ];
    }

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $corrupt
     */
    #[DataProvider('contractBreakingProvider')]
    public function testClassThatIsNotTheFunctionOfItsNameMeansTheNeonFiles(\Closure $corrupt, string $name): void
    {
        FunctionRegistry::has('LOWER');
        $valid = $this->readPayload();
        $valid['functions']['LOWER'] = CacheTestLower::class;
        $this->writePayload($corrupt($valid));

        $this->newProcess();
        $this->assertSame(Lower::class, FunctionRegistry::getScalar('LOWER'));
        $this->assertSame(Count::class, FunctionRegistry::getAggregate('COUNT'));
        $this->assertNull(FunctionRegistry::getScalar('COUNT'));
        $this->assertNotNull(FunctionRegistry::getScalar('UPPER'));
        $this->assertFalse(FunctionRegistry::has($name));
        $this->assertArrayNotHasKey(self::MARKER, $GLOBALS, 'A class of the cache ran');
        // The rebuilt cache holds the neon files' map.
        $this->assertSame(Lower::class, $this->readPayload()['functions']['LOWER']);
    }

    public function testWithoutPosixTheCacheIsNeitherReadNorWritten(): void
    {
        // A valid cache that maps SUB_CACHE, in a folder of its own.
        $planted = $this->tmpDir . '/planted';
        $fresh = $this->tmpDir . '/fresh';
        mkdir($planted);
        mkdir($fresh);
        $cache = json_encode([
            'version' => 4,
            'sources' => [$this->builtinNeon()],
            'functions' => ['SUB_CACHE' => 'SubprocessCacheFunction'],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents($planted . '/fiquela-functions.cache.json', $cache);
        touch($planted . '/fiquela-functions.cache.json', time() + 3600);

        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        $this->assertIsString($autoload);
        $script = $this->tmpDir . '/no-posix.php';
        file_put_contents($script, '<?php
require ' . var_export($autoload, true) . ';
final class SubprocessCacheFunction implements \FQL\Functions\Core\ScalarFunction
{
    public static function name(): string { return "SUB_CACHE"; }
    public static function execute(mixed $value): string { return (string) $value; }
}
foreach ([' . var_export($planted, true) . ', ' . var_export($fresh, true) . '] as $dir) {
    \FQL\Functions\FunctionRegistry::reset();
    \FQL\Functions\FunctionRegistry::setCacheDir($dir);
    echo function_exists("posix_geteuid") ? "posix " : "no-posix ";
    echo \FQL\Functions\FunctionRegistry::has("SUB_CACHE") ? "cache " : "neon ";
    echo \FQL\Functions\FunctionRegistry::has("LOWER") ? "lower\n" : "no-lower\n";
}
');
        $output = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' -d disable_functions=posix_geteuid ' . escapeshellarg($script) . ' 2>&1',
            $output,
            $exitCode
        );
        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame(['no-posix neon lower', 'no-posix neon lower'], $output);
        // The planted file is left as it was, and no cache is written.
        $this->assertSame($cache, file_get_contents($planted . '/fiquela-functions.cache.json'));
        $this->assertSame([], glob($fresh . '/*'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function earlierFunctionProvider(): iterable
    {
        yield 'an earlier scalar' => ['LOWER'];
        yield 'an earlier aggregate' => ['COUNT'];
    }

    #[DataProvider('earlierFunctionProvider')]
    public function testNameThatAsksTheRegistryWorksFromTheNeonFilesAndFromTheCache(string $asked): void
    {
        // A function of a loadConfig() file whose name() asks for a built-in function,
        // registered before it, run as two processes: the first builds the registry from
        // the neon files and writes the cache, the second reads it.
        $neon = $this->tmpDir . '/reentrant.neon';
        file_put_contents($neon, "scalar:\n    - ReentrantNameFunction\n");
        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        $this->assertIsString($autoload);
        $script = $this->tmpDir . '/reentrant.php';
        file_put_contents($script, '<?php
require ' . var_export($autoload, true) . ';
use FQL\Functions\FunctionRegistry;
final class ReentrantNameFunction implements \FQL\Functions\Core\ScalarFunction
{
    public static function name(): string { return FunctionRegistry::has(' . var_export($asked, true) . ') ? "REENTRANT" : "NOT_SEEN"; }
    public static function execute(mixed $value): string { return (string) $value; }
}
final class ReentrantExtraFunction implements \FQL\Functions\Core\ScalarFunction
{
    public static function name(): string { return "REENTRANT_EXTRA"; }
    public static function execute(mixed $value): string { return (string) $value; }
}
FunctionRegistry::setCacheDir(' . var_export($this->tmpDir, true) . ');
FunctionRegistry::loadConfig(' . var_export($neon, true) . ');
echo json_encode([
    FunctionRegistry::getScalar("REENTRANT"),
    FunctionRegistry::has("NOT_SEEN"),
    FunctionRegistry::has("REENTRANT_EXTRA"),
    FunctionRegistry::getScalar("LOWER"),
]);
');
        $run = function () use ($script): string {
            $output = [];
            exec(
                escapeshellarg(PHP_BINARY) . ' -d memory_limit=256M ' . escapeshellarg($script) . ' 2>&1',
                $output,
                $exitCode
            );
            $this->assertSame(0, $exitCode, implode("\n", $output));
            return implode("\n", $output);
        };

        $this->assertSame(
            json_encode(['ReentrantNameFunction', false, false, Lower::class]),
            $run(),
            'First bootstrap, from the neon files'
        );
        $payload = $this->readPayload();
        $this->assertSame([$this->builtinNeon(), $neon], $payload['sources']);
        $this->assertIsArray($payload['functions']);
        $this->assertSame('ReentrantNameFunction', $payload['functions']['REENTRANT']);
        // In the order the sources registered them: the asked function first.
        $names = array_keys($payload['functions']);
        $this->assertLessThan(array_search('REENTRANT', $names, true), array_search($asked, $names, true));

        // A valid entry only the cache has shows that the second process reads it.
        $this->writePayload(self::withFunction($payload, 'REENTRANT_EXTRA', 'ReentrantExtraFunction'));
        $this->assertSame(
            json_encode(['ReentrantNameFunction', false, true, Lower::class]),
            $run(),
            'Second bootstrap, from the cache'
        );
    }

    public function testCacheFileWritableByOthersIsNotRead(): void
    {
        FunctionRegistry::has('LOWER');
        $payload = $this->readPayload();
        $payload['functions']['CACHE_TEST'] = CacheTestFunction::class;
        $this->writePayload($payload);
        chmod($this->cacheFile(), 0666);

        $this->newProcess();
        $this->assertFalse(FunctionRegistry::has('CACHE_TEST'));
        $this->assertTrue(FunctionRegistry::has('LOWER'));

        // The rebuilt registry replaced the file with one only its owner writes.
        clearstatcache();
        $this->assertSame(0, fileperms($this->cacheFile()) & 0022);
        $this->assertArrayNotHasKey('CACHE_TEST', $this->readPayload()['functions']);
    }

    public function testSymlinkedCacheFileIsNotReadNorWrittenThrough(): void
    {
        FunctionRegistry::has('LOWER');
        $payload = $this->readPayload();
        $payload['functions']['CACHE_TEST'] = CacheTestFunction::class;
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
        $this->assertFalse(FunctionRegistry::has('CACHE_TEST'));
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
    private static function withFunction(array $payload, string $name, mixed $class): array
    {
        /** @var array<string, mixed> $functions */
        $functions = $payload['functions'];
        $functions[$name] = $class;
        $payload['functions'] = $functions;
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

/** @internal A valid replacement of LOWER. */
final class CacheTestLower implements ScalarFunction
{
    public static function name(): string
    {
        return 'LOWER';
    }

    public static function execute(mixed $value): string
    {
        return 'cache-test-lower';
    }
}

/** @internal Looks like a function, implements neither interface. */
final class CacheTestNotAFunction
{
    public static function name(): string
    {
        return 'CACHE_TEST';
    }

    public static function execute(mixed $value): string
    {
        $GLOBALS['fql_planted_cache_ran'] = true;
        return (string) $value;
    }
}

/** @internal Implements both interfaces, which register() refuses. */
final class CacheTestBothKinds implements ScalarFunction, AggregateFunction
{
    public static function name(): string
    {
        return 'CACHE_BOTH';
    }

    public static function execute(mixed $value): string
    {
        $GLOBALS['fql_planted_cache_ran'] = true;
        return (string) $value;
    }

    public static function initial(array $options = []): mixed
    {
        return null;
    }

    public static function accumulate(mixed $acc, mixed $value): mixed
    {
        return $acc;
    }

    public static function finalize(mixed $acc): mixed
    {
        return $acc;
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
