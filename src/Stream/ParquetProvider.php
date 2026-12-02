<?php

namespace FQL\Stream;

use Flow\Parquet\ParquetFile\Schema;
use Flow\Parquet\ParquetFile\Schema\Column;
use Flow\Parquet\ParquetFile\Schema\LogicalType;
use Flow\Parquet\ParquetFile\Schema\NestedColumn;
use Flow\Parquet\ParquetFile\Schema\PhysicalType;
use Flow\Parquet\Reader;
use FQL\Exception;
use FQL\Query\FileQuery;

/**
 * Reads Apache Parquet files through the optional `flow-php/parquet` package (PHP 8.3+).
 *
 * The package picks its engine on its own: the native `arrow` extension
 * (`flow-php/arrow-ext`) when it is loaded, the pure PHP implementation otherwise.
 *
 * Every row of the file is one record keyed by the root column names. LIST, MAP and STRUCT
 * columns are arrays. Temporal values become strings, like XLSX/ODS dates: DATE as
 * `Y-m-d`, TIMESTAMP (and INT96) as ISO 8601 (with microseconds when there are any),
 * TIME as `H:i:s` (`H:i:s.u` with a fraction). The file query path after the file
 * (`parquet(file.parquet).*`) does not select anything: the rows are always the root.
 */
abstract class ParquetProvider extends AbstractStream
{
    /** Composer package that reads Parquet files. */
    public const PACKAGE = 'flow-php/parquet';

    /** Lowest PHP version {@see PACKAGE} supports. */
    public const MINIMUM_PHP = '8.3.0';

    protected function __construct(private readonly string $parquetFilePath)
    {
    }

    /**
     * Whether Parquet files can be read here: PHP 8.3+ with `flow-php/parquet` installed.
     * The PHP version is checked first, so older PHP never loads the package classes.
     */
    public static function isAvailable(): bool
    {
        return version_compare(PHP_VERSION, self::MINIMUM_PHP, '>=')
            && class_exists(Reader::class);
    }

    public function getStream(?string $query): \ArrayIterator
    {
        return new \ArrayIterator(iterator_to_array($this->getStreamGenerator($query)));
    }

    /**
     * @throws Exception\UnableOpenFileException
     */
    public function getStreamGenerator(?string $query): \Generator
    {
        $file = null;
        try {
            $file = (new Reader())->read($this->parquetFilePath);
            // The footer is read lazily; reading the schema here reports a file that is not
            // Parquet as "unable to open" rather than as a read error.
            $normalizers = self::rootNormalizers($file->schema());
        } catch (\Throwable $throwable) {
            $file?->close();
            throw new Exception\UnableOpenFileException(
                sprintf('Unable to open Parquet file "%s": %s', $this->parquetFilePath, $throwable->getMessage()),
                previous: $throwable
            );
        }

        try {
            foreach ($file->values() as $row) {
                foreach ($normalizers as $name => $normalizer) {
                    if (isset($row[$name])) {
                        $row[$name] = $normalizer($row[$name]);
                    }
                }

                yield $row;
            }
        } catch (\Throwable $throwable) {
            throw new Exception\UnableOpenFileException(
                sprintf('Unable to read Parquet file "%s": %s', $this->parquetFilePath, $throwable->getMessage()),
                previous: $throwable
            );
        } finally {
            $file->close();
        }
    }

    public function provideSource(): string
    {
        return sprintf('parquet(%s)', FileQuery::pathToFql(basename($this->parquetFilePath)));
    }

    /**
     * A normalizer per root column holding a date, timestamp or time somewhere inside. The
     * other columns are passed through as the package returns them.
     *
     * The normalizers are built once from the schema, so a row costs one closure call per
     * temporal column and no schema lookups.
     *
     * @return array<string, \Closure(mixed): mixed>
     */
    private static function rootNormalizers(Schema $schema): array
    {
        $normalizers = [];
        foreach ($schema->columns() as $column) {
            $normalizer = self::normalizer($column);
            if ($normalizer !== null) {
                $normalizers[$column->name()] = $normalizer;
            }
        }

        return $normalizers;
    }

    /**
     * @return (\Closure(mixed): mixed)|null null when the column holds no temporal values
     */
    private static function normalizer(Column $column): ?\Closure
    {
        if (!$column instanceof NestedColumn) {
            return self::leafNormalizer($column);
        }

        if ($column->isList() || $column->isMap()) {
            $itemColumn = $column->isList() ? $column->getListElement() : $column->getMapValueColumn();
            $item = $itemColumn === null ? null : self::normalizer($itemColumn);
            if ($item === null) {
                return null;
            }

            // array_map() with a single array keeps the keys, so map keys stay as they are
            return static fn (mixed $value): mixed => is_array($value) ? array_map($item, $value) : $value;
        }

        $children = [];
        foreach ($column->children() as $child) {
            $normalizer = self::normalizer($child);
            if ($normalizer !== null) {
                $children[$child->name()] = $normalizer;
            }
        }

        if ($children === []) {
            return null;
        }

        return static function (mixed $value) use ($children): mixed {
            if (!is_array($value)) {
                return $value;
            }

            foreach ($children as $name => $normalizer) {
                if (isset($value[$name])) {
                    $value[$name] = $normalizer($value[$name]);
                }
            }

            return $value;
        };
    }

    /**
     * @return (\Closure(mixed): mixed)|null
     */
    private static function leafNormalizer(Column $column): ?\Closure
    {
        $logicalType = $column->logicalType()?->name();
        if ($logicalType === LogicalType::DATE) {
            return static fn (mixed $value): mixed => $value instanceof \DateTimeInterface
                ? $value->format('Y-m-d')
                : $value;
        }

        if (
            $logicalType === LogicalType::TIMESTAMP
            || $logicalType === LogicalType::TIME
            || $column->type() === PhysicalType::INT96
        ) {
            return self::normalizeTemporal(...);
        }

        return null;
    }

    private static function normalizeTemporal(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            // One format() call: without a fraction of a second this is the `c` format.
            return str_replace('.000000', '', $value->format('Y-m-d\TH:i:s.uP'));
        }

        if ($value instanceof \DateInterval) {
            $time = sprintf('%02d:%02d:%02d', $value->h + 24 * (int) $value->days, $value->i, $value->s);
            $microseconds = (int) round($value->f * 1_000_000);

            return $microseconds > 0 ? sprintf('%s.%06d', $time, $microseconds) : $time;
        }

        return $value;
    }
}
