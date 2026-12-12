<?php

namespace FQL\Sql\Parser;

use FQL\Sql\Ast\Node\SelectStatementNode;
use FQL\Sql\Token\TokenStream;

/**
 * Top-level FQL parser facade. Wires all clause / expression parsers together and
 * exposes a single `parse()` entry point that converts a TokenStream into an AST
 * (SelectStatementNode).
 *
 * Construct via `Parser::create()` for the default configuration; custom assembly is
 * possible via the constructor for testing or extension.
 */
final class Parser
{
    public function __construct(private readonly StatementParser $statementParser)
    {
    }

    /**
     * Builds the default parser with every clause/expression sub-parser wired up.
     */
    public static function create(): self
    {
        $expressionParser = new ExpressionParser();
        $conditionParser = new ConditionParser($expressionParser);
        $conditionGroupParser = new ConditionGroupParser($conditionParser);
        // ExpressionParser needs the group parser for CASE WHEN branches.
        $expressionParser->setConditionGroupParser($conditionGroupParser);

        $selectParser = new SelectClauseParser($expressionParser);
        $fromParser = new FromClauseParser();
        $joinParser = new JoinClauseParser($fromParser, $conditionGroupParser);
        $whereParser = new WhereClauseParser($conditionGroupParser);
        $havingParser = new HavingClauseParser($conditionGroupParser);
        $groupByParser = new GroupByClauseParser($expressionParser);
        $orderByParser = new OrderByClauseParser($expressionParser);
        // ExpressionParser needs the order-by parser for COLLECT_OBJECT's internal ORDER BY.
        $expressionParser->setOrderByParser($orderByParser);
        $limitParser = new LimitOffsetParser();
        $unionParser = new UnionParser();
        $intoParser = new IntoParser();
        $withParser = new WithClauseParser($fromParser);

        $statementParser = new StatementParser(
            $selectParser,
            $fromParser,
            $joinParser,
            $whereParser,
            $havingParser,
            $groupByParser,
            $orderByParser,
            $limitParser,
            $unionParser,
            $intoParser,
            $withParser
        );

        // FromClauseParser, UnionParser and WithClauseParser need the StatementParser
        // for nested statements (subquery sources, UNION RHS, CTE bodies).
        $fromParser->setStatementParser($statementParser);
        $unionParser->setStatementParser($statementParser);
        $withParser->setStatementParser($statementParser);

        return new self($statementParser);
    }

    /**
     * Parses one statement, which must take the whole input: a token after its end
     * (a stray `)`) is a parse error instead of being ignored.
     *
     * @throws ParseException
     */
    public function parse(TokenStream $stream): SelectStatementNode
    {
        $statement = $this->statementParser->parse($stream);
        if (!$stream->isAtEnd()) {
            throw ParseException::context($stream->peek(), 'statement (after the end of the query)');
        }
        return $statement;
    }
}
