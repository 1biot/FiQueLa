<?php

namespace FQL\Results;

use FQL\Exception\FileAlreadyExistsException;
use FQL\Exception\InvalidArgumentException;
use FQL\Exception\UnableOpenFileException;
use FQL\Functions;
use FQL\Interface\Results;
use FQL\Query\FileQuery;
use FQL\Stream\Writers\WriterFactory;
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
     * `link()`, see {@see publish()}.
     *
     * @throws FileAlreadyExistsException when the target exists, or appears while writing
     * @throws UnableOpenFileException when the target cannot be created with `link()`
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
        if (file_exists($target) || is_link($target)) {
            throw FileAlreadyExistsException::forPath($target);
        }

        $createdFolders = self::createFolders(dirname($target));
        $temporary = dirname($target) . DIRECTORY_SEPARATOR . '.fiquela-' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $writer = WriterFactory::create($fileQuery->withFile($temporary));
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
                    // Release the file; what was written is dropped below.
                    try {
                        $writer->close();
                    } catch (\Throwable) {
                    }
                }
                throw $e;
            }
            self::publish($temporary, $target);
        } catch (\Throwable $e) {
            @unlink($temporary);
            foreach ($createdFolders as $folder) {
                @rmdir($folder);
            }
            throw $e;
        }

        return $writer->getFileQuery()->withFile($target);
    }

    /**
     * Creates the folder and the folders above it that do not exist yet.
     *
     * @return list<string> the folders created, the deepest first
     */
    private static function createFolders(string $dir): array
    {
        $missing = [];
        for ($folder = $dir; !is_dir($folder) && dirname($folder) !== $folder; $folder = dirname($folder)) {
            $missing[] = $folder;
        }
        if ($missing !== []) {
            mkdir($dir, 0775, true);
        }
        return $missing;
    }

    /**
     * Creates the target as a hard link to the written file with `link()`, which in one
     * step creates it only when nothing is there: a file another process created
     * meanwhile is never replaced. There is no fallback (a check and `rename()` would
     * replace a file created between the two): without `link()`, disabled or refused by
     * a file system without hard links, the export fails.
     *
     * @throws FileAlreadyExistsException when the target appeared while writing
     * @throws UnableOpenFileException when the target cannot be created this way
     */
    private static function publish(string $temporary, string $target): void
    {
        if (!function_exists('link')) {
            throw new UnableOpenFileException(sprintf(
                'Cannot create "%s": INTO creates the target with link(), so that a file that appears '
                . 'meanwhile is never replaced, and link() is disabled.',
                $target
            ));
        }
        error_clear_last();
        if (@link($temporary, $target)) {
            @unlink($temporary);
            return;
        }
        $reason = error_get_last()['message'] ?? 'unknown error';
        clearstatcache(true, $target);
        if (file_exists($target) || is_link($target)) {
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
