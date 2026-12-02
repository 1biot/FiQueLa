<?php

namespace Stream;

use Flow\Parquet\ParquetFile\Schema;
use Flow\Parquet\ParquetFile\Schema\FlatColumn;
use Flow\Parquet\ParquetFile\Schema\ListElement;
use Flow\Parquet\ParquetFile\Schema\MapKey;
use Flow\Parquet\ParquetFile\Schema\MapValue;
use Flow\Parquet\ParquetFile\Schema\NestedColumn;
use Flow\Parquet\Writer;
use FQL\Enum\Format;
use FQL\Enum\Operator;
use FQL\Exception\FileNotFoundException;
use FQL\Exception\InvalidArgumentException;
use FQL\Exception\MissingDependencyException;
use FQL\Exception\NotImplementedException;
use FQL\Exception\UnableOpenFileException;
use FQL\Query\Provider as QueryProvider;
use FQL\Sql\Provider as SqlProvider;
use FQL\Stream\Parquet;
use FQL\Stream\Provider;
use PHPUnit\Framework\TestCase;

class ParquetTest extends TestCase
{
    private string $directory;
    private string $parquetFile;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/fiquela-parquet-' . uniqid();
        mkdir($this->directory, 0775, true);
        $this->parquetFile = $this->directory . '/products.parquet';

        if (Parquet::isAvailable()) {
            $this->createParquetFile($this->parquetFile);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testMissingDependencyException(): void
    {
        $tooOld = MissingDependencyException::forFormat('Parquet', 'flow-php/parquet', '99.0.0');
        $this->assertSame('missing-dependency', $tooOld->getRule());
        $this->assertSame(
            ['format' => 'Parquet', 'package' => 'flow-php/parquet', 'php' => '99.0.0'],
            $tooOld->getParams()
        );
        $this->assertStringContainsString('requires PHP 99.0.0 or newer', $tooOld->getMessage());

        $notInstalled = MissingDependencyException::forFormat('Parquet', 'flow-php/parquet', '8.0.0');
        $this->assertSame(
            'Reading Parquet files requires the "flow-php/parquet" package. '
            . 'Install it with "composer require flow-php/parquet".',
            $notInstalled->getMessage()
        );
    }

    public function testOpenWithoutDependency(): void
    {
        if (Parquet::isAvailable()) {
            $this->markTestSkipped('flow-php/parquet is installed and runs on this PHP version.');
        }

        file_put_contents($this->parquetFile, 'PAR1');

        $this->expectException(MissingDependencyException::class);
        Parquet::open($this->parquetFile);
    }

    public function testOpen(): void
    {
        $this->requireParquet();

        $this->assertInstanceOf(Parquet::class, Parquet::open($this->parquetFile));
        $this->assertInstanceOf(Parquet::class, Provider::fromFile($this->parquetFile));
        $this->assertInstanceOf(Parquet::class, Format::PARQUET->openFile($this->parquetFile));
    }

    public function testOpenFileNotExisted(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessage('File not found or not readable.');

        Parquet::open('/path/to/file/not/existed.parquet');
    }

    public function testStringIsNotImplemented(): void
    {
        $this->expectException(NotImplementedException::class);

        Parquet::string('PAR1');
    }

    public function testReadsRows(): void
    {
        $this->requireParquet();

        $rows = iterator_to_array(Parquet::open($this->parquetFile)->getStream(null));

        $this->assertCount(3, $rows);
        $this->assertSame(
            [
                'id' => 1,
                'name' => 'Keyboard',
                'price' => 49.9,
                'active' => true,
                'amount' => 12.34,
                'uid' => '0b9a3c4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e',
                'meta' => '{"color":"black"}',
                'created' => '2024-01-15',
                'updated' => '2024-01-15T10:20:30.123456+00:00',
                'at' => '10:20:30',
                'tags' => ['office', 'usb'],
                'attrs' => ['weight' => 450],
                'address' => ['city' => 'Praha', 'since' => '2020-05-01'],
                'history' => [
                    ['changed' => '2024-02-01T08:00:00+00:00', 'price' => 54.9],
                ],
            ],
            $rows[0]
        );
    }

    public function testNullValues(): void
    {
        $this->requireParquet();

        $rows = iterator_to_array(Parquet::open($this->parquetFile)->getStream(null));

        $this->assertSame(3, $rows[2]['id']);
        foreach ($rows[2] as $column => $value) {
            if ($column !== 'id') {
                $this->assertNull($value, sprintf('Column "%s" should be null', $column));
            }
        }
    }

    public function testTemporalValues(): void
    {
        $this->requireParquet();

        $rows = iterator_to_array(Parquet::open($this->parquetFile)->getStreamGenerator('*'), false);

        // whole seconds keep the short ISO 8601 form, a fraction of a second adds microseconds
        $this->assertSame('2024-03-01T00:00:00+00:00', $rows[1]['updated']);
        $this->assertSame('23:59:59.500000', $rows[1]['at']);
        $this->assertSame('1999-12-31', $rows[1]['created']);
        $this->assertSame(['city' => 'Brno', 'since' => null], $rows[1]['address']);
        $this->assertSame([], $rows[1]['history']);
    }

    public function testPhpEngine(): void
    {
        $this->requireParquet();

        $auto = Parquet::open($this->parquetFile);
        $php = Parquet::open($this->parquetFile)->setEngine('PHP');

        $this->assertSame('auto', $auto->getEngine());
        $this->assertSame('php', $php->getEngine());
        $this->assertSame(
            iterator_to_array($auto->getStream(null)),
            iterator_to_array($php->getStream(null))
        );
    }

    public function testUnknownEngine(): void
    {
        $this->requireParquet();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown Parquet engine "rust". Available: auto, php');

        Parquet::open($this->parquetFile)->setEngine('rust');
    }

    public function testProvideSource(): void
    {
        $this->requireParquet();

        $stream = Parquet::open($this->parquetFile);
        $this->assertSame('parquet(products.parquet)', $stream->provideSource());

        $stream->setEngine('php');
        $this->assertSame('parquet(products.parquet, "php")', $stream->provideSource());
    }

    public function testInvalidFile(): void
    {
        $this->requireParquet();

        $file = $this->directory . '/broken.parquet';
        file_put_contents($file, 'this is not a parquet file');

        $this->expectException(UnableOpenFileException::class);
        $this->expectExceptionMessage('Unable to open Parquet file');

        iterator_to_array(Parquet::open($file)->getStreamGenerator(null));
    }

    public function testFqlQuery(): void
    {
        $this->requireParquet();

        $results = SqlProvider::compile(
            'SELECT name, price, address.city AS city, tags
            FROM parquet(products.parquet).*
            WHERE price > 10 AND created >= "2000-01-01"
            ORDER BY price DESC',
            $this->directory
        )->toQuery()->execute()->fetchAll();

        $this->assertSame(
            [['name' => 'Keyboard', 'price' => 49.9, 'city' => 'Praha', 'tags' => ['office', 'usb']]],
            iterator_to_array($results)
        );
    }

    public function testFqlAggregateWithPhpEngine(): void
    {
        $this->requireParquet();

        $query = SqlProvider::compile(
            'SELECT COUNT(*) AS products, SUM(price) AS total, MAX(updated) AS last_update
            FROM parquet(products.parquet, engine: "php").*',
            $this->directory
        )->toQuery();

        $this->assertStringContainsString('FROM parquet(products.parquet, "php").*', (string) $query);
        $this->assertSame(
            [['products' => 3, 'total' => 59.89, 'last_update' => '2024-03-01T00:00:00+00:00']],
            iterator_to_array($query->execute()->fetchAll())
        );
    }

    public function testFluentFileQuery(): void
    {
        $this->requireParquet();

        $results = QueryProvider::fromFileQuery(sprintf('parquet(%s).*', $this->parquetFile))
            ->select('id', 'price')
            ->where('name', Operator::EQUAL, 'Mouse')
            ->execute()
            ->fetchAll();

        $this->assertSame([['id' => 2, 'price' => 9.99]], iterator_to_array($results));
    }

    public function testIntoCsv(): void
    {
        $this->requireParquet();

        $query = SqlProvider::compile(
            'SELECT id, name, created FROM parquet(products.parquet).* WHERE name IS NOT NULL INTO csv(export.csv)',
            $this->directory
        )->toQuery();
        $into = $query->getInto();
        $this->assertNotNull($into);
        $query->execute()->into($into);

        $this->assertSame(
            "id,name,created\n1,Keyboard,2024-01-15\n2,Mouse,1999-12-31\n",
            file_get_contents($this->directory . '/export.csv')
        );
    }

    private function requireParquet(): void
    {
        if (!Parquet::isAvailable()) {
            $this->markTestSkipped('Reading Parquet files needs flow-php/parquet on PHP 8.3+.');
        }
    }

    private function createParquetFile(string $path): void
    {
        $schema = Schema::with(
            FlatColumn::int64('id'),
            FlatColumn::string('name'),
            FlatColumn::double('price'),
            FlatColumn::boolean('active'),
            FlatColumn::decimal('amount', 10, 2),
            FlatColumn::uuid('uid'),
            FlatColumn::json('meta'),
            FlatColumn::date('created'),
            FlatColumn::dateTime('updated'),
            FlatColumn::time('at'),
            NestedColumn::list('tags', ListElement::string()),
            NestedColumn::map('attrs', MapKey::string(), MapValue::int32()),
            NestedColumn::struct('address', [FlatColumn::string('city'), FlatColumn::date('since')]),
            NestedColumn::list('history', ListElement::structure([
                FlatColumn::dateTime('changed'),
                FlatColumn::double('price'),
            ])),
        );

        $time = new \DateInterval('PT23H59M59S');
        $time->f = 0.5;

        (new Writer())->write($path, $schema, [
            [
                'id' => 1,
                'name' => 'Keyboard',
                'price' => 49.9,
                'active' => true,
                'amount' => 12.34,
                'uid' => '0b9a3c4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e',
                'meta' => '{"color":"black"}',
                'created' => new \DateTimeImmutable('2024-01-15'),
                'updated' => new \DateTimeImmutable('2024-01-15 10:20:30.123456', new \DateTimeZone('UTC')),
                'at' => new \DateInterval('PT10H20M30S'),
                'tags' => ['office', 'usb'],
                'attrs' => ['weight' => 450],
                'address' => ['city' => 'Praha', 'since' => new \DateTimeImmutable('2020-05-01')],
                'history' => [
                    [
                        'changed' => new \DateTimeImmutable('2024-02-01 08:00:00', new \DateTimeZone('UTC')),
                        'price' => 54.9,
                    ],
                ],
            ],
            [
                'id' => 2,
                'name' => 'Mouse',
                'price' => 9.99,
                'active' => false,
                'amount' => 0.5,
                'uid' => null,
                'meta' => null,
                'created' => new \DateTimeImmutable('1999-12-31'),
                'updated' => new \DateTimeImmutable('2024-03-01 00:00:00', new \DateTimeZone('UTC')),
                'at' => $time,
                'tags' => [],
                'attrs' => [],
                'address' => ['city' => 'Brno', 'since' => null],
                'history' => [],
            ],
            [
                'id' => 3,
                'name' => null,
                'price' => null,
                'active' => null,
                'amount' => null,
                'uid' => null,
                'meta' => null,
                'created' => null,
                'updated' => null,
                'at' => null,
                'tags' => null,
                'attrs' => null,
                'address' => null,
                'history' => null,
            ],
        ]);
    }
}
