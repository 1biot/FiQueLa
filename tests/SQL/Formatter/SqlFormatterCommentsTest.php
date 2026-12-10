<?php

namespace SQL\Formatter;

use FQL\Sql\Compiler;
use FQL\Sql\Formatter\FormatterOptions;
use FQL\Sql\Formatter\SqlFormatter;
use FQL\Sql\Token\Tokenizer;
use FQL\Sql\Token\TokenType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQL\Printer\AstShape;

require_once __DIR__ . '/../Printer/AstShape.php';

/**
 * SqlFormatter::format() keeps every comment, next to the line it belonged to.
 */
class SqlFormatterCommentsTest extends TestCase
{
    public function testCommentsStayNextToTheirLines(): void
    {
        $sql = "-- report\n"
            . "SELECT id, -- the id\n"
            . "  name /* the name */, price * 1.21 AS gross\n"
            . "  -- , stock\n"
            . "FROM json(a.json).data -- source\n"
            . "WHERE a = 1 /* x */ AND b = 2\n"
            . "-- ORDER BY a\n"
            . "LIMIT 5\n"
            . "-- the end";

        $this->assertSame(
            "-- report\n"
            . "SELECT\n"
            . "    id, -- the id\n"
            . "    name, /* the name */\n"
            . "    price * 1.21 AS gross\n"
            . "-- , stock\n"
            . "FROM json(a.json).data -- source\n"
            . "WHERE a = 1 AND b = 2 /* x */\n"
            . "-- ORDER BY a\n"
            . "LIMIT 5\n"
            . "-- the end",
            (new SqlFormatter())->format($sql)
        );
    }

    public function testFieldsOnOneLine(): void
    {
        $formatter = new SqlFormatter(new FormatterOptions(fieldsPerLine: false));
        $this->assertSame(
            "SELECT id, name -- the id\nFROM json(a.json)",
            $formatter->format("SELECT id, -- the id\n name FROM json(a.json)")
        );
    }

    public function testCommentsAfterALineCommentStartANewLine(): void
    {
        $this->assertSame(
            "SELECT a\nFROM json(a.json) -- one\n-- two\nWHERE a = 1 /* three */ -- four",
            (new SqlFormatter())->format("SELECT a FROM json(a.json) -- one\n-- two\nWHERE a /* three */ = 1 -- four")
        );
        $this->assertSame(
            "SELECT a\nFROM json(a.json) /* one */ -- two\n/* three */",
            (new SqlFormatter())->format("SELECT a FROM json(a.json) /* one */ -- two\n/* three */")
        );
    }

    public function testNestedStatementsKeepTheirComments(): void
    {
        $this->assertSame(
            "WITH a AS (\n"
            . "    SELECT x -- inner\n"
            . "    FROM json(a.json)\n"
            . ")\n"
            . "SELECT *\n"
            . "FROM a\n"
            . "UNION ALL\n"
            . "-- second\n"
            . "SELECT *\n"
            . "FROM json(b.json) -- last",
            (new SqlFormatter())->format(
                "WITH a AS (SELECT x -- inner\n FROM json(a.json)) SELECT * FROM a UNION ALL\n-- second\nSELECT * FROM json(b.json) -- last"
            )
        );
    }

    public function testWithoutCommentsTheOutputIsUnchanged(): void
    {
        $sql = 'SELECT a, b FROM json(a.json) WHERE a = 1 ORDER BY b DESC LIMIT 5';
        $formatter = new SqlFormatter();
        $this->assertSame($formatter->formatStatement((new Compiler($sql))->toAst()), $formatter->format($sql));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function queries(): array
    {
        return [
            'everywhere' => ["/* a */ SELECT /* b */ DISTINCT /* c */ a /* d */, b -- e\n FROM /* f */ json(a.json) /* g */ WHERE /* h */ a = 1 # i\n GROUP BY a -- j\n HAVING a > 1 /* k */ ORDER BY a /* l */ LIMIT 1 /* m */ OFFSET 2 -- n\n"],
            'multi-line block' => ["SELECT a /* one\n two */ FROM json(a.json)"],
            'in parentheses' => ["SELECT (a /* x */ + b) * c FROM json(a.json) WHERE (a = 1 -- y\n OR b = 2)"],
            'join' => ["SELECT a.x FROM json(a.json) AS a -- left\n JOIN json(b.json) AS b /* right */ ON a.id = b.id"],
            'join subquery' => ["SELECT * FROM json(a.json) AS a JOIN (SELECT id -- inner\n FROM json(b.json)) AS b ON a.id = b.id"],
            'into' => ["SELECT a FROM json(a.json) -- read\nINTO csv(out.csv) -- write"],
            'describe' => ["-- what is in it\nDESCRIBE json(a.json) -- all of it"],
            'explain' => ["EXPLAIN -- plan\nSELECT a FROM json(a.json)"],
            'clauses out of order' => ["SELECT a FROM json(a.json) LIMIT 5 -- five\nORDER BY a -- sorted"],
            'only comments around' => ["\n-- one\n\n-- two\nSELECT a FROM json(a.json)\n\n-- three\n"],
        ];
    }

    #[DataProvider('queries')]
    public function testEveryCommentIsKeptAndTheQueryIsTheSame(string $sql): void
    {
        foreach ([new FormatterOptions(), new FormatterOptions(fieldsPerLine: false, uppercaseKeywords: false)] as $options) {
            $formatted = (new SqlFormatter($options))->format($sql);
            $this->assertSame(self::comments($sql), self::comments($formatted), $formatted);
            $this->assertEquals(
                AstShape::of((new Compiler($sql))->toAst()),
                AstShape::of((new Compiler($formatted))->toAst()),
                $formatted
            );
        }
    }

    /**
     * @return list<string> the comments of the query, sorted
     */
    private static function comments(string $sql): array
    {
        $comments = [];
        foreach ((new Tokenizer())->tokenize($sql) as $token) {
            if ($token->type === TokenType::COMMENT_LINE || $token->type === TokenType::COMMENT_BLOCK) {
                $comments[] = rtrim($token->raw);
            }
        }
        sort($comments);
        return $comments;
    }
}
