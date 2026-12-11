<?php

namespace Results;

use FQL\Query\Provider;
use FQL\Results\Stream;
use PHPUnit\Framework\TestCase;

class FullSortBufferTest extends TestCase
{
    private static string $bigFile;
    private static string $mixedFile;

    public static function setUpBeforeClass(): void
    {
        // 12 rows of 1 MB: past the 8 MB the sort keeps in memory, so it spills to a file.
        $big = [];
        for ($i = 0; $i < 12; $i++) {
            $big[] = ['id' => $i, 'score' => ($i * 7) % 12, 'blob' => str_repeat(chr(65 + $i), 1024 * 1024)];
        }
        self::$bigFile = tempnam(sys_get_temp_dir(), 'fql-sort-big-') . '.json';
        file_put_contents(self::$bigFile, json_encode($big));

        $mixed = [
            ['id' => 1, 'grp' => 'b', 'v' => 3],
            ['id' => 2, 'grp' => 'a', 'v' => null],
            ['id' => 3, 'v' => 7],
            ['id' => 4, 'grp' => 'a', 'v' => 7],
            ['id' => 5, 'grp' => 'b', 'v' => 3.5, 'nested' => ['x' => [1, 2]]],
            ['id' => 6, 'grp' => null, 'v' => -1],
            ['id' => 7, 'grp' => 'a', 'v' => 7],
        ];
        self::$mixedFile = tempnam(sys_get_temp_dir(), 'fql-sort-mixed-') . '.json';
        file_put_contents(self::$mixedFile, json_encode($mixed));
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$bigFile);
        @unlink(self::$mixedFile);
    }

    public function testRowsPastTheMemoryBufferComeBackSortedAndWhole(): void
    {
        $sql = 'SELECT * FROM json(' . self::$bigFile . ').* ORDER BY score DESC';

        foreach ([Provider::fql($sql)->execute(Stream::class), Provider::fql($sql)->execute()] as $result) {
            $rows = iterator_to_array($result, false);
            $this->assertSame([11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1, 0], array_column($rows, 'score'));
            foreach ($rows as $row) {
                $this->assertSame(str_repeat(chr(65 + $row['id']), 1024 * 1024), $row['blob']);
            }
        }
    }

    public function testMultiColumnSortIsStableAndSameForEveryConsumer(): void
    {
        $sql = 'SELECT * FROM json(' . self::$mixedFile . ').* ORDER BY grp ASC, v DESC';

        $stream = iterator_to_array(Provider::fql($sql)->execute(Stream::class), false);
        $default = iterator_to_array(Provider::fql($sql)->execute(), false);

        $this->assertSame([3, 6, 4, 7, 2, 5, 1], array_column($stream, 'id'));
        $this->assertSame($stream, $default);
        $this->assertSame(['x' => [1, 2]], $stream[5]['nested']);
    }

    public function testStoppingEarlyClosesTheTemporaryStream(): void
    {
        $result = Provider::fql('SELECT * FROM json(' . self::$bigFile . ').* ORDER BY score DESC')
            ->execute(Stream::class);
        $before = count(get_resources('stream'));

        $seen = 0;
        foreach ($result as $row) {
            if (++$seen === 2) {
                break;
            }
        }
        gc_collect_cycles();

        $this->assertSame(2, $seen);
        $this->assertSame($before, count(get_resources('stream')));
        $this->assertSame(12, iterator_count($result->getIterator()));
    }
}
