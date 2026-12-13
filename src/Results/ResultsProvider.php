<?php

namespace FQL\Results;

use FQL\Exception\FileAlreadyExistsException;
use FQL\Exception\InvalidArgumentException;
use FQL\Exception\UnableOpenFileException;
use FQL\Functions;
use FQL\Interface\Results;
use FQL\Interface\Writer;
use FQL\Query\FileQuery;
use FQL\Stream\Writers\WriterFactory;
use FQL\Utils\FileQueryPathValidator;
use FQL\Traits\Helpers\EnhancedNestedArrayAccessor;

/**
 * @phpstan-import-type StreamProviderArrayIteratorValue from Stream
 * @implements \IteratorAggregate<StreamProviderArrayIteratorValue>
 */
abstract class ResultsProvider implements Results, \IteratorAggregate
{
    use EnhancedNestedArrayAccessor;

    protected int $lastIntoWriteCount = 0;

    /**
     * @param class-string|null $dto
     * @return \Generator<StreamProviderArrayIteratorValue|object>
     */
    public function fetchAll(?string $dto = null): \Generator
    {
        foreach ($this->getIterator() as $resultItem) {
            yield $this->mapArrayToObject($resultItem, $dto);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    /**
     * @param class-string|null $dto
     * @return \Generator<StreamProviderArrayIteratorValue|object>
     * @throws InvalidArgumentException
     */
    public function fetchNth(int|string $n, ?string $dto = null): \Generator
    {
        if (!is_int($n) && !in_array($n, ['even', 'odd'], true)) {
            throw new InvalidArgumentException(
                "Invalid parameter: $n. Allowed values are an integer, 'even', or 'odd'."
            );
        }

        $index = 0; // Record index
        foreach ($this->getIterator() as $item) {
            $matchesNth = false;

            if ($n === 'even') {
                $matchesNth = $index % 2 === 0;
            } elseif ($n === 'odd') {
                $matchesNth = $index % 2 !== 0;
            } elseif (is_int($n)) {
                $matchesNth = ($index + 1) % $n === 0;
            }

            if ($matchesNth) {
                yield $this->mapArrayToObject($item, $dto);
            }

            $index++;
        }
    }

    /**
     * @param class-string|null $dto
     * @return StreamProviderArrayIteratorValue|object|null
     */
    public function fetch(?string $dto = null): mixed
    {
        foreach ($this->getIterator() as $item) {
            return $this->mapArrayToObject($item, $dto);
        }
        return null;
    }

    public function exists(): bool
    {
        return $this->fetch() !== null;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function fetchSingle(string $key): mixed
    {
        $item = $this->fetch();
        if (!is_array($item)) {
            return null;
        }

        return $this->accessNestedValue($item, $key, false);
    }

    public function count(): int
    {
        return iterator_count($this->getIterator());
    }

    /**
     * Sum of the numeric values of `$key`; values that are not numeric count as 0,
     * so an empty result (or one without numeric values) sums to 0.
     */
    public function sum(string $key): float
    {
        $sum = 0;
        foreach ($this->getIterator() as $item) {
            $value = $item[$key] ?? 0;
            $sum += is_numeric($value) ? $value : 0;
        }

        return $sum;
    }

    /**
     * Sum of the numeric values divided by the number of rows, rounded. Null for an
     * empty result or when no value of `$key` is numeric.
     */
    public function avg(string $key, int $decimalPlaces = 2): ?float
    {
        $average = $this->average($key);
        return $average === null ? null : round($average, $decimalPlaces);
    }

    /**
     * Smallest numeric value of `$key`; values that are not numeric (also `null` and
     * a missing key) are skipped. Null for an empty result or when no value is numeric.
     */
    public function min(string $key): ?float
    {
        $min = null;
        foreach ($this->numericValues($key) as $value) {
            $min = $min === null ? $value : min($min, $value);
        }

        return $min;
    }

    /**
     * Largest numeric value of `$key`; values that are not numeric (also `null` and
     * a missing key) are skipped. Null for an empty result or when no value is numeric.
     */
    public function max(string $key): ?float
    {
        $max = null;
        foreach ($this->numericValues($key) as $value) {
            $max = $max === null ? $value : max($max, $value);
        }

        return $max;
    }

    /**
     * Unrounded {@see avg()} in one pass over the rows.
     */
    protected function average(string $key): ?float
    {
        $sum = 0;
        $rows = 0;
        $hasNumeric = false;
        foreach ($this->getIterator() as $item) {
            $rows++;
            $value = $item[$key] ?? null;
            if (is_numeric($value)) {
                $sum += $value;
                $hasNumeric = true;
            }
        }

        return $hasNumeric ? $sum / $rows : null;
    }

    /**
     * @return \Generator<float>
     */
    private function numericValues(string $key): \Generator
    {
        foreach ($this->getIterator() as $item) {
            $value = $item[$key] ?? null;
            if (is_numeric($value)) {
                yield (float) $value;
            }
        }
    }

    /**
     * Writes every row to the target of the file query. The rows go to a temporary file
     * in the target's folder, and the target appears only once all of them are written
     * and the writer is closed. When reading or writing a row fails, the exception is
     * passed on and what this call created is removed: the temporary file and the
     * folders it made for the target, when they are empty. The target is created with
     * `link()`, see {@see publish()}. A `file://` URL is the path PHP opens for it
     * ({@see FileQueryPathValidator::localPath()}). The path is resolved as the file system
     * resolves it, each `..` after the part before it
     * ({@see FileQueryPathValidator::resolveWritePath()}), and the file is written there.
     *
     * The file query returned is the target with the format, parameters and selector of
     * the file written. Its file is the target as given, or the path of the file written
     * when the target is a `file://` URL or has a `..`, which reading it may not resolve
     * as writing did (`missing/../existing/out.csv`).
     *
     * A target that is a stream (`php://output`, a stream wrapper such as `s3://`) cannot
     * be written aside and created at the end: it is written directly, row by row; it is
     * refused as existing only when the stream can tell, and a failed export leaves in it
     * what was written.
     *
     * @throws FileAlreadyExistsException when the target exists, or appears while writing
     * @throws UnableOpenFileException when the target names a folder, its folder cannot be
     *     created, or the target cannot be created with `link()`
     * @throws \FQL\Exception\FileQueryException
     * @throws \FQL\Exception\InvalidFormatException
     */
    public function into(FileQuery|string $fileQuery): ?FileQuery
    {
        if (is_string($fileQuery)) {
            $fileQuery = new FileQuery($fileQuery);
        }

        $this->lastIntoWriteCount = 0;

        $target = $fileQuery->file;
        if ($target === null) {
            throw new InvalidArgumentException('Missing target file in INTO file query.');
        }
        $path = FileQueryPathValidator::localPath($target);
        if ($path === null) {
            $writer = WriterFactory::create($fileQuery);
            $this->writeRows($writer);
            return $writer->getFileQuery();
        }
        if (preg_match('~(?:^|[\\\\/])\.{0,2}$~', $path) === 1) {
            throw new UnableOpenFileException(sprintf('Cannot write "%s": it names a folder, not a file.', $target));
        }
        $folder = FileQueryPathValidator::resolveWritePath(dirname($path));
        if ($folder === false) {
            throw new UnableOpenFileException(sprintf('Cannot write "%s": its path runs through a symlink loop.', $target));
        }
        $folder = rtrim($folder, DIRECTORY_SEPARATOR);
        $file = $folder . DIRECTORY_SEPARATOR . basename($path);
        if (file_exists($file) || is_link($file)) {
            throw FileAlreadyExistsException::forPath($target);
        }

        $createdFolders = self::createFolders($folder);
        $temporary = $folder . DIRECTORY_SEPARATOR . '.fiquela-' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $writer = WriterFactory::create($fileQuery->withFile($temporary));
            $this->writeRows($writer);
            self::publish($temporary, $file, $target);
        } catch (\Throwable $e) {
            @unlink($temporary);
            foreach ($createdFolders as $created) {
                @rmdir($created);
            }
            if ($e instanceof UnableOpenFileException && str_contains($e->getMessage(), $temporary)) {
                // The temporary file is this call's own: the error is about the target.
                throw new UnableOpenFileException(
                    str_replace($temporary, $target, $e->getMessage()),
                    (int) $e->getCode(),
                    $e
                );
            }
            throw $e;
        }

        $opensTheFile = $path === $target && preg_match('~(?:^|[\\\\/])\.\.(?:[\\\\/]|$)~', $path) !== 1;
        return $writer->getFileQuery()->withFile($opensTheFile ? $target : $file);
    }

    /**
     * Writes every row and closes the writer. When reading or writing a row fails, the
     * writer is closed too (its own error, if any, is dropped) and the first error is
     * passed on.
     */
    private function writeRows(Writer $writer): void
    {
        $closed = false;
        try {
            foreach ($this->getIterator() as $row) {
                // Every column, integer keys too (a CSV read with useHeader: "0"):
                // each writer names such a column by its key as text.
                $writer->write($row);
                $this->lastIntoWriteCount++;
            }
            $closed = true;
            $writer->close();
        } catch (\Throwable $e) {
            if (!$closed) {
                try {
                    $writer->close();
                } catch (\Throwable) {
                }
            }
            throw $e;
        }
    }

    /**
     * Creates the folder and the folders above it that do not exist yet, one by one, and
     * lists the ones this call created: a folder another process creates meanwhile is not
     * listed, so it is never removed.
     *
     * @param string $dir a path without `.`, `..` or symlinks
     * @return list<string> the folders created, the deepest first
     * @throws UnableOpenFileException when a folder cannot be created
     */
    private static function createFolders(string $dir): array
    {
        $missing = [];
        for ($folder = $dir; !is_dir($folder) && dirname($folder) !== $folder; $folder = dirname($folder)) {
            $missing[] = $folder;
        }
        $created = [];
        foreach (array_reverse($missing) as $folder) {
            if (@mkdir($folder, 0775)) {
                array_unshift($created, $folder);
            } elseif (!is_dir($folder)) {
                foreach ($created as $made) {
                    @rmdir($made);
                }
                throw new UnableOpenFileException(sprintf('Cannot create the folder "%s".', $folder));
            }
        }
        return $created;
    }

    /**
     * Creates the target as a hard link to the written file with `link()`, which in one
     * step creates it only when nothing is there: a file another process created
     * meanwhile is never replaced. There is no fallback (a check and `rename()` would
     * replace a file created between the two): without `link()`, disabled or refused by
     * a file system without hard links, the export fails.
     *
     * @param string $file the path of the target, resolved
     * @param string $target the target as given, for the messages
     * @throws FileAlreadyExistsException when the target appeared while writing
     * @throws UnableOpenFileException when the target cannot be created this way
     */
    private static function publish(string $temporary, string $file, string $target): void
    {
        if (!function_exists('link')) {
            throw new UnableOpenFileException(sprintf(
                'Cannot create "%s": INTO creates the target with link(), so that a file that appears '
                . 'meanwhile is never replaced, and link() is disabled.',
                $target
            ));
        }
        error_clear_last();
        if (@link($temporary, $file)) {
            @unlink($temporary);
            return;
        }
        $reason = error_get_last()['message'] ?? 'unknown error';
        clearstatcache(true, $file);
        if (file_exists($file) || is_link($file)) {
            throw FileAlreadyExistsException::forPath($target);
        }
        throw new UnableOpenFileException(sprintf(
            'Cannot create "%s": INTO creates the target with link(), so that a file that appears '
            . 'meanwhile is never replaced, and it failed (%s); the folder must be on a file system '
            . 'with hard links.',
            $target,
            $reason
        ));
    }

    protected function getLastIntoWriteCount(): int
    {
        return $this->lastIntoWriteCount;
    }

    /**
     * @param StreamProviderArrayIteratorValue $data
     * @param class-string|null $className
     * @return StreamProviderArrayIteratorValue|object
     */
    private function mapArrayToObject(array $data, ?string $className = null): mixed
    {
        if ($className === null) {
            return $data;
        }

        try {
            $reflectionClass = new \ReflectionClass($className);
            $constructor = $reflectionClass->getConstructor();
            if ($constructor) {
                $params = $constructor->getParameters();

                $constructorArgs = [];
                foreach ($params as $param) {
                    $paramName = $param->getName();
                    $constructorArgs[] = $data[$paramName] ?? $param->getDefaultValue();
                }

                $instance = $reflectionClass->newInstanceArgs($constructorArgs);
                return $instance;
            }

            $instance = $reflectionClass->newInstance();
            foreach ($data as $key => $value) {
                if (!is_string($key)) {
                    continue;
                } elseif (!$reflectionClass->hasProperty($key)) {
                    continue;
                }

                $property = $reflectionClass->getProperty($key);
                if ($property->isPublic()) {
                    $instance->$key = $value;
                }
            }

            return $instance;
        } catch (\ReflectionException $e) {
            user_error("Cannot map array to object of type $className: " . $e->getMessage(), E_USER_WARNING);
            return $data;
        }
    }
}
