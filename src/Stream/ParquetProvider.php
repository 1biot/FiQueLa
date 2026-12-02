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
 * {@see setEngine()} with {@see ENGINE_PHP} forces the PHP implementation, e.g. for a file
 * the native engine refuses.
 *
 * Every row of the file is one record keyed by the root column names. LIST, MAP and STRUCT
 * columns are arrays. Temporal values become strings, like XLSX/ODS dates: DATE as
 * `Y-m-d`, TIMESTAMP (and INT96) as ISO 8601 (with microseconds when there are any),
 * TIME as `H:i:s` (`H:i:s.u` with a fraction). The file query path after the file
 * (`parquet(file.parquet).*`) does not select anything: the rows are always the root.
 */
abstract class ParquetProvider extends AbstractStream
{
    public const ENGINE_AUTO = 'auto';
    public const ENGINE_PHP = 'php';

    /** Composer package that reads Parquet files. */
    public const PACKAGE = 'flow-php/parquet';

    /** Lowest PHP version {@see PACKAGE} supports. */
    public const MINIMUM_PHP = '8.3.0';

    private string $engine = self::ENGINE_AUTO;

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

    /**
     * Whether the native `arrow` extension is loaded and used by {@see ENGINE_AUTO}.
     */
    public static function isNativeEngineLoaded(): bool
    {
        return extension_loaded('arrow');
    }

    /**
     * @throws Exception\InvalidArgumentException
     */
    public function setEngine(string $engine): self
    {
        $engine = strtolower($engine);
        if (!in_array($engine, [self::ENGINE_AUTO, self::ENGINE_PHP], true)) {
            throw new Exception\InvalidArgumentException(
                sprintf('Unknown Parquet engine "%s". Available: auto, php', $engine)
            );
        }

        $this->engine = $engine;
        return $this;
    }

    public function getEngine(): string
    {
        return $this->engine;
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
            $reader = $this->engine === self::ENGINE_PHP ? Reader::php() : new Reader();
            $file = $reader->read($this->parquetFilePath);
            // The footer is read lazily; reading the schema here reports a file that is not
            // Parquet as "unable to open" rather than as a read error.
            $temporalColumns = self::temporalRootColumns($file->schema());
        } catch (\Throwable $throwable) {
            $file?->close();
            throw new Exception\UnableOpenFileException(
                sprintf('Unable to open Parquet file "%s": %s', $this->parquetFilePath, $throwable->getMessage()),
                previous: $throwable
            );
        }

        try {
            foreach ($file->values() as $row) {
                foreach ($temporalColumns as $name => $column) {
                    if (isset($row[$name])) {
                        $row[$name] = self::normalizeValue($row[$name], $column);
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
        $params = [FileQuery::pathToFql(basename($this->parquetFilePath))];
        if ($this->engine !== self::ENGINE_AUTO) {
            $params[] = sprintf('"%s"', $this->engine);
        }

        return sprintf('parquet(%s)', implode(', ', $params));
    }

    /**
     * Root columns holding a date, timestamp or time somewhere inside. Only these are
     * normalized, the other values are passed through as the package returns them.
     *
     * @return array<string, Column>
     */
    private static function temporalRootColumns(Schema $schema): array
    {
        $columns = [];
        foreach ($schema->columns() as $column) {
            if (self::holdsTemporalValues($column)) {
                $columns[$column->name()] = $column;
            }
        }

        return $columns;
    }

    private static function holdsTemporalValues(Column $column): bool
    {
        if ($column instanceof NestedColumn) {
            foreach ($column->children() as $child) {
                if (self::holdsTemporalValues($child)) {
                    return true;
                }
            }

            return false;
        }

        if ($column->type() === PhysicalType::INT96) {
            return true;
        }

        return in_array(
            $column->logicalType()?->name(),
            [LogicalType::DATE, LogicalType::TIMESTAMP, LogicalType::TIME],
            true
        );
    }

    private static function normalizeValue(mixed $value, Column $column): mixed
    {
        if ($value === null) {
            return null;
        }

        if (!$column instanceof NestedColumn) {
            return self::normalizeTemporal($value, $column->logicalType()?->name() === LogicalType::DATE);
        }

        if (!is_array($value)) {
            return self::normalizeTemporal($value, false);
        }

        if ($column->isList()) {
            $element = $column->getListElement();
            foreach ($value as $key => $item) {
                $value[$key] = self::normalizeValue($item, $element);
            }

            return $value;
        }

        if ($column->isMap()) {
            $valueColumn = $column->getMapValueColumn();
            if ($valueColumn === null) {
                return $value;
            }

            foreach ($value as $key => $item) {
                $value[$key] = self::normalizeValue($item, $valueColumn);
            }

            return $value;
        }

        foreach ($column->children() as $child) {
            $name = $child->name();
            if (array_key_exists($name, $value)) {
                $value[$name] = self::normalizeValue($value[$name], $child);
            }
        }

        return $value;
    }

    private static function normalizeTemporal(mixed $value, bool $isDate): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            if ($isDate) {
                return $value->format('Y-m-d');
            }

            return $value->format($value->format('u') === '000000' ? 'c' : 'Y-m-d\TH:i:s.uP');
        }

        if ($value instanceof \DateInterval) {
            $time = sprintf('%02d:%02d:%02d', $value->h + 24 * (int) $value->days, $value->i, $value->s);
            $microseconds = (int) round($value->f * 1_000_000);

            return $microseconds > 0 ? sprintf('%s.%06d', $time, $microseconds) : $time;
        }

        return $value;
    }
}
