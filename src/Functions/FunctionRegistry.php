<?php

namespace FQL\Functions;

use FQL\Exception\FunctionRegistrationException;
use FQL\Functions\Core\AggregateFunction;
use FQL\Functions\Core\ScalarFunction;
use Nette\Neon\Neon;

/**
 * Global static registry of FQL functions (scalar + aggregate).
 *
 * Loads the built-in list from `src/Functions/functions.neon` on first use,
 * optionally caches the resolved `name → class-string` map into a JSON file
 * for fast subsequent bootstraps. Users may register/unregister/override
 * functions at runtime and load additional neon configs.
 *
 * Case-insensitive: all names are stored upper-cased; `getScalar('lower')`
 * and `getScalar('LOWER')` are equivalent.
 *
 * Duplicate registration is strict — registering a name already present throws
 * {@see FunctionRegistrationException}. Use {@see override()} to explicitly
 * replace an existing entry.
 *
 * Cache resolution (by priority), the first writable folder wins. There is no
 * cache at all without `ext-posix` and on Windows, where the owner of a cache
 * file cannot be checked: the registry is built from the neon sources then.
 *  1. `setCacheDir($dir)` — explicit user location
 *  2. library root (`__DIR__`)
 *  3. `fiquela-<euid>` in `sys_get_temp_dir()`, a folder of the current
 *     user with permissions `0700`. It is created when missing; an existing
 *     one is used only when it is a directory (not a symlink) owned by the
 *     current user that neither group nor others may write.
 *  4. no cache — parse neon every bootstrap
 *
 * The cache is data, never code: `fiquela-functions.cache.json` holds the
 * version, the source list and one map of upper-cased names to class names in
 * the order the sources register them, and is read with `json_decode()`. It is
 * read only when it is a regular file (not a symlink) owned by the current
 * user that neither group nor others may write, and used only when its version
 * and sources match and every class is what {@see register()} accepts under
 * its name: a scalar or an aggregate function (the kind comes from the class)
 * whose `name()` is that name. The classes are checked after the file is
 * trusted, since that loads them, and added to the registry one by one in that
 * order, as the neon files add them, so a `name()` that asks the registry
 * (`has('COUNT')`) sees the same functions in both cases and never starts
 * another bootstrap. Anything else, a file of the PHP format of 3.10.0 and
 * older (`fiquela-functions.compiled.php`, never read) included, means the
 * registry is built from the neon sources. The cache is written to a temporary
 * file in the same folder and renamed over the old one, so no process reads a
 * half-written file and a symlink in its place is replaced, not written
 * through.
 *
 * `loadConfig($path)` appends the given neon file as an additional source;
 * the cache key incorporates the source list + mtimes for invalidation.
 *
 * The cache holds only what the sources declare (the built-in neon and the
 * `loadConfig()` files). Changes made at runtime with `register()`,
 * `override()` and `unregister()` live in the current process only, so an
 * application registers its functions in every bootstrap and the next
 * process starts from the same cached state.
 */
final class FunctionRegistry
{
    private const CACHE_FILENAME = 'fiquela-functions.cache.json';

    /**
     * Bumped when the cache content changes meaning. Version 2: the cache no
     * longer contains runtime registrations. Version 3: JSON instead of PHP
     * code, in a file of another name. Version 4: one map of every function in
     * the order the sources register them, instead of a scalar and an
     * aggregate map.
     */
    private const CACHE_VERSION = 4;

    /** A larger file is not a cache this registry wrote. */
    private const CACHE_MAX_BYTES = 1048576;

    /** A class name as PHP writes it, without the leading backslash. */
    private const CLASS_NAME_PATTERN =
        '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/';

    /** @var array<string, class-string<ScalarFunction>>|null */
    private static ?array $scalar = null;

    /** @var array<string, class-string<AggregateFunction>>|null */
    private static ?array $aggregate = null;

    private static ?string $cacheDir = null;

    /** @var string[] */
    private static array $sources = [];

    /**
     * Configure where the compiled cache file lives. Pass `null` to fall back
     * to the default resolution (library root → system temp → none).
     */
    public static function setCacheDir(?string $dir): void
    {
        self::$cacheDir = $dir;
        // Invalidate in-memory state so the next access re-bootstraps with the
        // new cache location.
        self::$scalar = null;
        self::$aggregate = null;
    }

    /**
     * Appends a user neon config to the registry sources and re-bootstraps.
     * The file follows the same format as `functions.neon`:
     *
     * ```neon
     * scalar:
     *     - My\App\Functions\Slugify
     * aggregate:
     *     - My\App\Functions\Median
     * ```
     *
     * Entries merge with (or override) the built-in list depending on
     * name collisions — colliding names follow `register()`'s strict policy
     * and throw; explicit override requires {@see override()}.
     */
    public static function loadConfig(string $neonPath): void
    {
        if (!is_file($neonPath) || !is_readable($neonPath)) {
            throw new FunctionRegistrationException(
                sprintf('Function config file not found or unreadable: %s', $neonPath)
            );
        }
        if (!in_array($neonPath, self::$sources, true)) {
            self::$sources[] = $neonPath;
        }
        self::$scalar = null;
        self::$aggregate = null;
    }

    /**
     * Registers a new function class for the current process. Throws on
     * duplicate name — use {@see override()} to replace an existing entry.
     * The registration is not written to the compiled cache: call it in every
     * bootstrap.
     *
     * @param class-string $class
     */
    public static function register(string $class): void
    {
        self::ensureBootstrapped();
        self::registerInternal($class, override: false);
    }

    /**
     * Registers a function class, replacing any existing entry with the same
     * name. Useful for swapping built-ins (e.g. a stricter `Lower`). Applies
     * to the current process only, like {@see register()}.
     *
     * @param class-string $class
     */
    public static function override(string $class): void
    {
        self::ensureBootstrapped();
        self::registerInternal($class, override: true);
    }

    /**
     * Removes a function by name (built-in or user-registered) for the
     * current process. Throws when the name is unknown.
     */
    public static function unregister(string $name): void
    {
        self::ensureBootstrapped();
        $upper = strtoupper($name);
        if (isset(self::$scalar[$upper])) {
            unset(self::$scalar[$upper]);
        } elseif (isset(self::$aggregate[$upper])) {
            unset(self::$aggregate[$upper]);
        } else {
            throw new FunctionRegistrationException(
                sprintf('Cannot unregister unknown function "%s"', $name)
            );
        }
    }

    /**
     * Returns the scalar implementation class for a name, or `null` when the
     * name is unknown or refers to an aggregate.
     *
     * @return class-string<ScalarFunction>|null
     */
    public static function getScalar(string $name): ?string
    {
        self::ensureBootstrapped();
        return self::$scalar[strtoupper($name)] ?? null;
    }

    /**
     * Returns the aggregate implementation class for a name, or `null` when
     * the name is unknown or refers to a scalar function.
     *
     * @return class-string<AggregateFunction>|null
     */
    public static function getAggregate(string $name): ?string
    {
        self::ensureBootstrapped();
        return self::$aggregate[strtoupper($name)] ?? null;
    }

    public static function has(string $name): bool
    {
        self::ensureBootstrapped();
        $upper = strtoupper($name);
        return isset(self::$scalar[$upper]) || isset(self::$aggregate[$upper]);
    }

    public static function isAggregate(string $name): bool
    {
        self::ensureBootstrapped();
        return isset(self::$aggregate[strtoupper($name)]);
    }

    /**
     * Full snapshot of the registry keyed by upper-cased name.
     *
     * @return array{scalar: array<string, class-string>, aggregate: array<string, class-string>}
     */
    public static function all(): array
    {
        self::ensureBootstrapped();
        return [
            'scalar' => self::$scalar ?? [],
            'aggregate' => self::$aggregate ?? [],
        ];
    }

    /**
     * Clears all in-memory state. Next access re-bootstraps from the source
     * neon files (and the existing cache, if valid). Intended for tests;
     * production code should rarely need this.
     */
    public static function reset(): void
    {
        self::$scalar = null;
        self::$aggregate = null;
        self::$sources = [];
        self::$cacheDir = null;
    }

    /* ----------------------------------------------------------------- */
    /*  Internals                                                        */
    /* ----------------------------------------------------------------- */

    private static function ensureBootstrapped(): void
    {
        if (self::$scalar !== null && self::$aggregate !== null) {
            return;
        }

        $sources = self::allSources();
        $cacheFile = self::cacheFilePath();
        if ($cacheFile !== null && self::isCacheFresh($cacheFile, $sources)) {
            $cached = self::loadCache($cacheFile);
            if ($cached !== null && self::adoptCache($cached)) {
                return;
            }
        }

        self::$scalar = [];
        self::$aggregate = [];
        $registered = [];
        foreach ($sources as $path) {
            $registered += self::loadSource($path);
        }
        if ($cacheFile !== null) {
            self::writeCache($cacheFile, $registered);
        }
    }

    /**
     * @param class-string $class
     * @return string the name it is registered under
     */
    private static function registerInternal(string $class, bool $override): string
    {
        // `\App\Fn` and `App\Fn` are one class; the registry and its cache keep the latter.
        $class = ltrim($class, '\\');
        if (!class_exists($class)) {
            throw new FunctionRegistrationException(
                sprintf('Function class "%s" does not exist', $class)
            );
        }

        $isScalar = is_subclass_of($class, ScalarFunction::class);
        $isAggregate = is_subclass_of($class, AggregateFunction::class);

        if (!$isScalar && !$isAggregate) {
            throw new FunctionRegistrationException(sprintf(
                'Class "%s" must implement %s or %s',
                $class,
                ScalarFunction::class,
                AggregateFunction::class
            ));
        }
        if ($isScalar && $isAggregate) {
            throw new FunctionRegistrationException(sprintf(
                'Class "%s" implements both Scalar and Aggregate contracts — pick one',
                $class
            ));
        }

        /** @var class-string<ScalarFunction|AggregateFunction> $class */
        $name = strtoupper($class::name());
        if ($name === '') {
            throw new FunctionRegistrationException(sprintf(
                'Class "%s" returned an empty name()',
                $class
            ));
        }

        if (!$override) {
            if (isset(self::$scalar[$name]) || isset(self::$aggregate[$name])) {
                throw new FunctionRegistrationException(sprintf(
                    'Function "%s" is already registered. Use override() to replace it',
                    $name
                ));
            }
        } else {
            unset(self::$scalar[$name], self::$aggregate[$name]);
        }

        if ($isScalar) {
            /** @var class-string<ScalarFunction> $class */
            self::$scalar[$name] = $class;
        } else {
            /** @var class-string<AggregateFunction> $class */
            self::$aggregate[$name] = $class;
        }
        return $name;
    }

    /**
     * @return string[]
     */
    private static function allSources(): array
    {
        return array_merge([self::builtinNeonPath()], self::$sources);
    }

    private static function builtinNeonPath(): string
    {
        return __DIR__ . '/functions.neon';
    }

    /**
     * Registers the functions of a neon file, scalars then aggregates.
     *
     * @return array<string, class-string> the functions registered, in order
     */
    private static function loadSource(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new FunctionRegistrationException(
                sprintf('Function source "%s" not found or unreadable', $path)
            );
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new FunctionRegistrationException(
                sprintf('Failed to read function source "%s"', $path)
            );
        }
        try {
            /** @var array{scalar?: string[], aggregate?: string[]}|mixed $decoded */
            $decoded = Neon::decode($raw);
        } catch (\Throwable $e) {
            throw new FunctionRegistrationException(
                sprintf('Malformed neon in "%s": %s', $path, $e->getMessage()),
                0,
                $e
            );
        }

        if (!is_array($decoded)) {
            throw new FunctionRegistrationException(
                sprintf('Function config "%s" must be a mapping with "scalar" / "aggregate" keys', $path)
            );
        }

        $registered = [];
        foreach ($decoded['scalar'] ?? [] as $class) {
            if (!is_string($class)) {
                throw new FunctionRegistrationException(
                    sprintf('Non-string scalar entry in "%s"', $path)
                );
            }
            /** @var class-string $class */
            $class = ltrim($class, '\\');
            $registered[self::registerInternal($class, override: false)] = $class;
        }
        foreach ($decoded['aggregate'] ?? [] as $class) {
            if (!is_string($class)) {
                throw new FunctionRegistrationException(
                    sprintf('Non-string aggregate entry in "%s"', $path)
                );
            }
            /** @var class-string $class */
            $class = ltrim($class, '\\');
            $registered[self::registerInternal($class, override: false)] = $class;
        }
        return $registered;
    }

    private static function cacheFilePath(): ?string
    {
        // Without the owner of the file the cache cannot be trusted: no cache.
        if (self::effectiveUid() === null) {
            return null;
        }

        $candidates = [];
        if (self::$cacheDir !== null) {
            $candidates[] = rtrim(self::$cacheDir, '/\\');
        }
        $candidates[] = __DIR__;

        foreach ($candidates as $dir) {
            // The cache is written next to the old one and renamed over it,
            // so the folder itself has to be writable.
            if (is_dir($dir) && is_writable($dir)) {
                return $dir . DIRECTORY_SEPARATOR . self::CACHE_FILENAME;
            }
        }

        $tempDir = self::userTempDir(sys_get_temp_dir());
        return $tempDir === null ? null : $tempDir . DIRECTORY_SEPARATOR . self::CACHE_FILENAME;
    }

    /**
     * The effective user id of the process, or `null` when it cannot be
     * known: without `ext-posix`, and on Windows (`fileowner()` returns 0
     * there). `getmyuid()` is not used, it returns the owner of the script.
     */
    private static function effectiveUid(): ?int
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid')) {
            return null;
        }
        return posix_geteuid();
    }

    /**
     * The private cache folder of the current user in `$baseDir`
     * (`fiquela-<euid>`, created with permissions `0700`), or `null` when it
     * cannot be created, is not a directory (a symlink included), belongs to
     * another user or may be written by group or others. Another user who
     * creates the folder first only disables the cache.
     */
    private static function userTempDir(string $baseDir): ?string
    {
        $uid = self::effectiveUid();
        if ($uid === null) {
            return null;
        }

        $dir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . 'fiquela-' . $uid;
        if (@mkdir($dir, 0700)) {
            // mkdir() applies the umask; make sure of the permissions.
            @chmod($dir, 0700);
        }

        clearstatcache(true, $dir);
        $stat = @lstat($dir);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000) {
            return null;
        }
        if ($stat['uid'] !== $uid || ($stat['mode'] & 0022) !== 0) {
            return null;
        }
        return $dir;
    }

    /**
     * The `lstat()` of a cache file that may be read, or `null`: a regular
     * file, not a symlink, owned by the current user, that neither group nor
     * others may write. Never without the effective user id (no `ext-posix`,
     * Windows).
     *
     * @return array<int|string, int>|null
     */
    private static function trustedCacheStat(string $cacheFile): ?array
    {
        $uid = self::effectiveUid();
        if ($uid === null) {
            return null;
        }
        clearstatcache(true, $cacheFile);
        $stat = @lstat($cacheFile);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }
        return ($stat['mode'] & 0022) === 0 && $stat['uid'] === $uid ? $stat : null;
    }

    /**
     * The content of a trusted cache file ({@see trustedCacheStat()}), or
     * `null`. The file read is the file checked: when the name is replaced
     * between the check and `fopen()`, the opened file is another one and is
     * not read.
     */
    private static function readCacheFile(string $cacheFile): ?string
    {
        $checked = self::trustedCacheStat($cacheFile);
        if ($checked === null) {
            return null;
        }
        $handle = @fopen($cacheFile, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $opened = fstat($handle);
            if ($opened === false || $opened['dev'] !== $checked['dev'] || $opened['ino'] !== $checked['ino']) {
                return null;
            }
            $content = stream_get_contents($handle, self::CACHE_MAX_BYTES + 1);
        } finally {
            fclose($handle);
        }
        return is_string($content) && strlen($content) <= self::CACHE_MAX_BYTES ? $content : null;
    }

    /**
     * @param string[] $sources
     */
    private static function isCacheFresh(string $cacheFile, array $sources): bool
    {
        if (!is_file($cacheFile)) {
            return false;
        }
        $cacheMtime = filemtime($cacheFile);
        if ($cacheMtime === false) {
            return false;
        }
        foreach ($sources as $src) {
            if (!is_file($src)) {
                continue;
            }
            $srcMtime = filemtime($src);
            if ($srcMtime === false || $srcMtime > $cacheMtime) {
                return false;
            }
        }
        return true;
    }

    /**
     * The function map of a cache file, or `null` when it is not trusted, not
     * JSON, of another version or source list, or its map is not a map of
     * upper-cased names to class names. No class is loaded here:
     * {@see adoptCache()} checks them.
     *
     * @return array<string, string>|null
     */
    private static function loadCache(string $cacheFile): ?array
    {
        $content = self::readCacheFile($cacheFile);
        if ($content === null) {
            return null;
        }
        try {
            /** @var mixed $payload */
            $payload = json_decode($content, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($payload) || ($payload['version'] ?? null) !== self::CACHE_VERSION) {
            return null;
        }
        // The source list includes the loadConfig() files: a cache written
        // for another list is rebuilt.
        if (($payload['sources'] ?? null) !== self::allSources()) {
            return null;
        }
        return self::cachedMap($payload['functions'] ?? null);
    }

    /**
     * Takes the functions of a trusted cache into the registry one by one, in
     * the order the cache lists them, which is the order the sources register
     * them; each class is checked with {@see cachedKind()} first. Meanwhile
     * the registry holds the functions taken so far, as it holds the functions
     * registered so far while the neon files are read: a `name()` that asks
     * the registry (`has('COUNT')`) sees the same functions as then, and never
     * starts another bootstrap. False at the first class that fails; the
     * caller then builds the registry from the neon files.
     *
     * @param array<string, string> $functions
     */
    private static function adoptCache(array $functions): bool
    {
        self::$scalar = [];
        self::$aggregate = [];
        foreach ($functions as $name => $class) {
            $kind = self::cachedKind($name, $class);
            if ($kind === ScalarFunction::class) {
                /** @var class-string<ScalarFunction> $class */
                self::$scalar[$name] = $class;
            } elseif ($kind === AggregateFunction::class) {
                /** @var class-string<AggregateFunction> $class */
                self::$aggregate[$name] = $class;
            } else {
                return false;
            }
        }
        return true;
    }

    /**
     * The kind of a class of the cache, as {@see register()} decides it, or
     * `null` when register() would not accept the class under that name: an
     * existing class that implements one of the two function interfaces, not
     * both, and whose `name()` is the name.
     *
     * @return class-string<ScalarFunction>|class-string<AggregateFunction>|null
     */
    private static function cachedKind(string $name, string $class): ?string
    {
        try {
            $interfaces = class_exists($class) ? class_implements($class) : false;
            if ($interfaces === false) {
                return null;
            }
            $isScalar = isset($interfaces[ScalarFunction::class]);
            if ($isScalar === isset($interfaces[AggregateFunction::class])) {
                return null;
            }
            /** @var class-string<ScalarFunction|AggregateFunction> $class */
            if (strtoupper($class::name()) !== $name) {
                return null;
            }
            return $isScalar ? ScalarFunction::class : AggregateFunction::class;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The function map of the cache, or `null` unless every key is an
     * upper-cased name and every value a class name.
     *
     * @return array<string, string>|null
     */
    private static function cachedMap(mixed $map): ?array
    {
        if (!is_array($map)) {
            return null;
        }
        foreach ($map as $name => $class) {
            if (
                !is_string($name)
                || $name === ''
                || $name !== strtoupper($name)
                || !is_string($class)
                || preg_match(self::CLASS_NAME_PATTERN, $class) !== 1
            ) {
                return null;
            }
        }
        /** @var array<string, string> $map */
        return $map;
    }

    /**
     * Writes the functions the sources registered, in the order they did.
     * Called only right after the bootstrap, before any runtime register /
     * override / unregister.
     *
     * The content goes to a new temporary file in the same folder, which is
     * then renamed over the cache file: a process that reads the cache reads
     * either the old file or the whole new one, and a symlink in its place is
     * replaced instead of written through. Nothing is written when the
     * content cannot be JSON (a source path that is not UTF-8).
     *
     * @param array<string, class-string> $functions
     */
    private static function writeCache(string $path, array $functions): void
    {
        $payload = [
            'version' => self::CACHE_VERSION,
            'sources' => self::allSources(),
            'functions' => $functions,
        ];
        try {
            $content = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        } catch (\JsonException) {
            return;
        }

        $tmpPath = sprintf('%s.%s.tmp', $path, bin2hex(random_bytes(8)));
        // Mode "x" creates the file and fails when anything (a symlink too)
        // already exists under the name.
        $handle = @fopen($tmpPath, 'x');
        if ($handle === false) {
            return;
        }
        $written = @fwrite($handle, $content);
        fclose($handle);
        // Never writable by group or others, otherwise the next bootstrap
        // would refuse the file.
        if ($written !== strlen($content) || !@chmod($tmpPath, 0644 & ~umask()) || !@rename($tmpPath, $path)) {
            @unlink($tmpPath);
        }
    }
}
