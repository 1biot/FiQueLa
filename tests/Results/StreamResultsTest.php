<?php

namespace Results;

use FQL\Enum\Operator;
use FQL\Stream\Json;
use PHPUnit\Framework\TestCase;

class StreamResultsTest extends TestCase
{
    private Json $left;
    private Json $right;

    protected function setUp(): void
    {
        $leftData = [
            ['id' => 1, 'group' => 'A', 'value' => 10],
            ['id' => 2, 'group' => 'A', 'value' => 20],
            ['id' => 3, 'group' => 'B', 'value' => 50],
        ];
        $rightData = [
            ['id' => 1, 'label' => 'One'],
            ['id' => 3, 'label' => 'Three'],
            ['id' => 4, 'label' => 'Four'],
        ];

        $this->left = Json::string(json_encode($leftData));
        $this->right = Json::string(json_encode($rightData));
    }

    public function testDistinctOrderLimitOffset(): void
    {
        $query = $this->left->query()
            ->select('`group`')
            ->distinct()
            ->orderBy('group')->asc()
            ->limit(1, 1);

        $rows = iterator_to_array($query->execute()->fetchAll());

        $this->assertSame([
            ['group' => 'B'],
        ], $rows);
    }

    public function testGroupByHavingWithAggregate(): void
    {
        $query = $this->left->query()
            ->select('`group`')
            ->sum('value')->as('total')
            ->groupBy('group')
            ->having('total', Operator::GREATER_THAN, 40)
            ->orderBy('total')->desc();

        $rows = iterator_to_array($query->execute()->fetchAll());

        $this->assertSame([
            ['group' => 'B', 'total' => 50],
        ], $rows);
    }

    public function testLeftJoinAddsNullRows(): void
    {
        $rightQuery = $this->right->query()->select('id, label');
        $query = $this->left->query()
            ->select('id')
            ->select('r.label')->as('label')
            ->leftJoin($rightQuery, 'r')->on('id', Operator::EQUAL, 'id')
            ->orderBy('id')->asc();

        $rows = iterator_to_array($query->execute()->fetchAll());

        $this->assertCount(3, $rows);
        $this->assertSame(['One', null, 'Three'], array_column($rows, 'label'));
    }

    public function testRightJoinIncludesUnmatchedRightRows(): void
    {
        $rightQuery = $this->right->query()->select('id, label');
        $query = $this->left->query()
            ->select('id')
            ->select('value')
            ->select('r.id')->as('rightId')
            ->select('r.label')->as('label')
            ->rightJoin($rightQuery, 'r')
            ->on('id', Operator::EQUAL, 'id');

        $rows = iterator_to_array($query->execute()->fetchAll());

        // The left table stays at the top of the row and the right one under its
        // alias; the right row no left row matched comes last, with NULL left columns.
        $this->assertSame([
            ['id' => 1, 'value' => 10, 'rightId' => 1, 'label' => 'One'],
            ['id' => 3, 'value' => 50, 'rightId' => 3, 'label' => 'Three'],
            ['id' => null, 'value' => null, 'rightId' => 4, 'label' => 'Four'],
        ], $rows);
    }

    public function testOrderByNestedFieldAsc(): void
    {
        $data = [
            ['id' => 1, 'meta' => ['priority' => 3]],
            ['id' => 2, 'meta' => ['priority' => 1]],
            ['id' => 3, 'meta' => ['priority' => 2]],
        ];

        $stream = Json::string(json_encode($data));
        $rows = iterator_to_array(
            $stream->query()
                ->orderBy('meta.priority')->asc()
                ->execute()
                ->fetchAll()
        );

        $this->assertSame([2, 3, 1], array_column($rows, 'id'));
    }

    public function testOrderByNestedFieldDesc(): void
    {
        $data = [
            ['id' => 1, 'brand' => ['name' => 'Charlie']],
            ['id' => 2, 'brand' => ['name' => 'Alpha']],
            ['id' => 3, 'brand' => ['name' => 'Bravo']],
        ];

        $stream = Json::string(json_encode($data));
        $rows = iterator_to_array(
            $stream->query()
                ->orderBy('brand.name')->desc()
                ->execute()
                ->fetchAll()
        );

        $this->assertSame([1, 3, 2], array_column($rows, 'id'));
    }

    public function testOrderByDeeplyNestedField(): void
    {
        $data = [
            ['id' => 1, 'a' => ['b' => ['c' => 30]]],
            ['id' => 2, 'a' => ['b' => ['c' => 10]]],
            ['id' => 3, 'a' => ['b' => ['c' => 20]]],
        ];

        $stream = Json::string(json_encode($data));
        $rows = iterator_to_array(
            $stream->query()
                ->orderBy('a.b.c')->asc()
                ->execute()
                ->fetchAll()
        );

        $this->assertSame([2, 3, 1], array_column($rows, 'id'));
    }

    public function testOrderByNestedFieldWithMissingKeys(): void
    {
        $data = [
            ['id' => 1, 'meta' => ['score' => 5]],
            ['id' => 2],
            ['id' => 3, 'meta' => ['score' => 2]],
        ];

        $stream = Json::string(json_encode($data));
        $rows = iterator_to_array(
            $stream->query()
                ->orderBy('meta.score')->asc()
                ->execute()
                ->fetchAll()
        );

        // null sorts first in PHP spaceship operator
        $this->assertSame(2, $rows[0]['id']);
        $this->assertSame(3, $rows[1]['id']);
        $this->assertSame(1, $rows[2]['id']);
    }

    public function testOrderByNestedFieldWithSelect(): void
    {
        $data = [
            ['id' => 1, 'brand' => ['name' => 'Charlie', 'code' => 'C']],
            ['id' => 2, 'brand' => ['name' => 'Alpha', 'code' => 'A']],
            ['id' => 3, 'brand' => ['name' => 'Bravo', 'code' => 'B']],
        ];

        $stream = Json::string(json_encode($data));
        $rows = iterator_to_array(
            $stream->query()
                ->select('id', 'brand')
                ->orderBy('brand.name')->asc()
                ->execute()
                ->fetchAll()
        );

        $this->assertSame([2, 3, 1], array_column($rows, 'id'));
    }

    public function testFullJoinIncludesUnmatchedRightRows(): void
    {
        $rightQuery = $this->right->query()->select('id, label');
        $query = $this->left->query()
            ->select('id')
            ->select('r.label')->as('label')
            ->fullJoin($rightQuery, 'r')
            ->on('id', Operator::EQUAL, 'id');

        $rows = iterator_to_array($query->execute()->fetchAll());
        $labels = array_column($rows, 'label');

        $this->assertCount(4, $rows);
        $this->assertContains('Four', $labels);
    }
}
