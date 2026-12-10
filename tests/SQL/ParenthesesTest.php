<?php

namespace SQL;

use FQL\Sql\Ast\Expression\BinaryOpNode;
use FQL\Sql\Ast\Expression\ConditionExpressionNode;
use FQL\Sql\Ast\Expression\ConditionGroupNode;
use FQL\Sql\Ast\Expression\LiteralNode;
use FQL\Sql\Ast\Expression\ParenthesizedNode;
use FQL\Sql\Ast\Expression\UnaryMinusNode;
use FQL\Sql\Parser\ParseException;
use FQL\Sql\Provider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Parentheses in expressions, a unary minus, and arithmetic wherever a value is
 * written (CAST, IN, BETWEEN).
 */
class ParenthesesTest extends TestCase
{
    private const DATA = '{"data":['
        . '{"id":1,"price":300,"cost":200,"stock":null},'
        . '{"id":2,"price":100,"cost":90,"stock":5},'
        . '{"id":3,"price":500,"cost":100,"stock":0}'
        . ']}';

    private static string $file;

    public static function setUpBeforeClass(): void
    {
        self::$file = tempnam(sys_get_temp_dir(), 'fql-parentheses-') . '.json';
        file_put_contents(self::$file, self::DATA);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$file);
    }

    /**
     * @return list<array<int|string, mixed>>
     */
    private function fql(string $sql): array
    {
        $sql = str_replace('{f}', 'json(' . self::$file . ').data', $sql);
        return iterator_to_array(Provider::compile($sql)->toQuery()->execute()->fetchAll(), false);
    }

    /**
     * @return array<string, array{string, list<mixed>}>
     */
    public static function values(): array
    {
        return [
            'parentheses first' => ['(price - cost) * 2', [200, 20, 800]],
            'without them' => ['price - cost * 2', [-100, -80, 300]],
            'right side' => ['price - (cost - 100)', [200, 110, 500]],
            'nested' => ['((price + 1) * (cost + 1)) / 1', [60501, 9191, 50601]],
            'in a function' => ['ROUND((price + cost) / 3, 1)', [166.7, 63.3, 200.0]],
            'unary minus' => ['-price', [-300, -100, -500]],
            'unary minus of parentheses' => ['-(price - cost)', [-100, -10, -400]],
            'double minus' => ['- -price', [300, 100, 500]],
            'times a negative number' => ['price * -1', [-300, -100, -500]],
            'minus a negative number' => ['price - -1', [301, 101, 501]],
            'unary minus of null' => ['-stock', [null, -5, 0]],
            'cast of arithmetic' => ['CAST(price * 1.21 AS INT)', [363, 121, 605]],
        ];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('values')]
    public function testValues(string $expression, array $expected): void
    {
        $this->assertSame($expected, array_column($this->fql("SELECT $expression AS v FROM {f}"), 'v'));
    }

    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function conditions(): array
    {
        return [
            'operand in parentheses' => ['(price - cost) > 50', [1, 3]],
            'group of conditions' => ['(id = 1 OR id = 2)', [1, 2]],
            'both' => ['(price - cost) > 50 AND (id = 2 OR id = 3)', [3]],
            'group starting with an operand' => ['((price - cost) > 50 OR id = 2)', [1, 2, 3]],
            'operand on the right' => ['price > (cost * 2)', [3]],
            'is null' => ['(stock) IS NULL', [1]],
            'not in' => ['(id + 1) NOT IN (2, 3)', [3]],
            'in with arithmetic' => ['id IN (1 + 1, 4 - 1)', [2, 3]],
            'between with arithmetic' => ['price BETWEEN 50 * 2 AND 300 - 1', [2]],
            'unary minus' => ['-price < -200', [1, 3]],
        ];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('conditions')]
    public function testConditions(string $where, array $expected): void
    {
        $this->assertSame($expected, array_column($this->fql("SELECT id FROM {f} WHERE $where"), 'id'));
    }

    public function testOrderByAndHavingWithParentheses(): void
    {
        $this->assertSame([3, 1, 2], array_column($this->fql('SELECT id FROM {f} ORDER BY (price - cost) DESC'), 'id'));
        $this->assertSame([3, 1, 2], array_column($this->fql('SELECT id FROM {f} ORDER BY -price'), 'id'));
        $this->assertSame(
            [['n' => 3]],
            $this->fql('SELECT COUNT(*) AS n FROM {f} HAVING (SUM(price) - SUM(cost)) / COUNT(*) > 100')
        );
    }

    public function testTheTree(): void
    {
        $field = Provider::compile('SELECT (a + b) * -c, -1, - 2 FROM json(a.json)')->toAst()->fields;

        $product = $field[0]->expression;
        $this->assertInstanceOf(BinaryOpNode::class, $product);
        $this->assertInstanceOf(ParenthesizedNode::class, $product->left);
        $this->assertSame('(a + b)', $product->left->span?->slice('SELECT (a + b) * -c, -1, - 2 FROM json(a.json)'));
        $this->assertInstanceOf(UnaryMinusNode::class, $product->right);

        // A minus before a number is part of the number, also with a space.
        foreach ([$field[1]->expression, $field[2]->expression] as $index => $number) {
            $this->assertInstanceOf(LiteralNode::class, $number);
            $this->assertSame(-1 - $index, $number->value);
        }
    }

    public function testAConditionGroupStaysAGroup(): void
    {
        $where = Provider::compile('SELECT a FROM json(a.json) WHERE (a = 1) AND (b + 1) > 2')->toAst()->where;
        $this->assertNotNull($where);
        $entries = $where->conditions->entries;
        $this->assertInstanceOf(ConditionGroupNode::class, $entries[0]['condition']);
        $this->assertInstanceOf(ConditionExpressionNode::class, $entries[1]['condition']);
        $this->assertInstanceOf(ParenthesizedNode::class, $entries[1]['condition']->left);
    }

    public function testUnclosedParenthesesAreAParseError(): void
    {
        $this->expectException(ParseException::class);
        Provider::compile('SELECT (a + b FROM json(a.json)')->toAst();
    }
}
