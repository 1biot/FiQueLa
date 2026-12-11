<?php

namespace Results;

use FQL\Query\Provider;
use FQL\Results\InMemory;
use FQL\Results\Stream;
use PHPUnit\Framework\TestCase;

class JoinPassesTest extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/fql-join-' . uniqid('', true);
        mkdir(self::$dir);
        $files = [
            'a.json' => [['id' => 1, 'name' => 'A1'], ['id' => 2, 'name' => 'A2'], ['id' => 3, 'name' => 'A3']],
            'b.json' => [['id' => 1, 'bval' => 'B1'], ['id' => 2, 'bval' => 'B2']],
            'c.json' => [['id' => 1, 'cval' => 'C1'], ['id' => 3, 'cval' => 'C3']],
        ];
        foreach ($files as $name => $rows) {
            file_put_contents(self::$dir . '/' . $name, json_encode($rows));
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir(self::$dir);
    }

    private function source(string $name): string
    {
        return 'json(' . self::$dir . '/' . $name . ').*';
    }

    public function testTwoInnerJoinsEachUseTheirOwnRightTable(): void
    {
        $sql = sprintf(
            'SELECT id, name, b.bval, c.cval FROM %s INNER JOIN %s AS b ON id = id INNER JOIN %s AS c ON id = id',
            $this->source('a.json'),
            $this->source('b.json'),
            $this->source('c.json')
        );

        $rows = iterator_to_array(Provider::fql($sql)->execute(), false);

        $this->assertSame([['id' => 1, 'name' => 'A1', 'b.bval' => 'B1', 'c.cval' => 'C1']], $rows);
    }

    public function testTwoLeftJoinsEachUseTheirOwnRightTable(): void
    {
        $sql = sprintf(
            'SELECT id, b.bval, c.cval FROM %s LEFT JOIN %s AS b ON id = id LEFT JOIN %s AS c ON id = id ORDER BY id',
            $this->source('a.json'),
            $this->source('b.json'),
            $this->source('c.json')
        );

        $rows = iterator_to_array(Provider::fql($sql)->execute(), false);

        $this->assertSame([
            ['id' => 1, 'b.bval' => 'B1', 'c.cval' => 'C1'],
            ['id' => 2, 'b.bval' => 'B2', 'c.cval' => null],
            ['id' => 3, 'b.bval' => null, 'c.cval' => 'C3'],
        ], $rows);
    }

    public function testStreamWithJoinGivesTheSameRowsOnEveryPass(): void
    {
        $sql = sprintf(
            'SELECT id, name, b.bval FROM %s INNER JOIN %s AS b ON id = id',
            $this->source('a.json'),
            $this->source('b.json')
        );
        $result = Provider::fql($sql)->execute(Stream::class);

        $first = iterator_to_array($result, false);
        $second = iterator_to_array($result, false);

        $this->assertCount(2, $first);
        $this->assertSame($first, $second);
        $this->assertSame(2, $result->count());
    }

    public function testDefaultResultOfJoinMatchesTheStream(): void
    {
        $sql = sprintf(
            'SELECT id, name, b.bval FROM %s LEFT JOIN %s AS b ON id = id ORDER BY name DESC',
            $this->source('a.json'),
            $this->source('b.json')
        );

        $default = Provider::fql($sql)->execute();
        $stream = Provider::fql($sql)->execute(Stream::class);

        $this->assertInstanceOf(InMemory::class, $default);
        $this->assertSame(iterator_to_array($stream, false), iterator_to_array($default, false));
        $this->assertSame(['A3', 'A2', 'A1'], array_column(iterator_to_array($default, false), 'name'));
    }
}
