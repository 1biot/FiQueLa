<?php

namespace FQL\Sql\Formatter;

use FQL\Sql\Token\Token;
use FQL\Sql\Token\TokenType;

/**
 * The comments of the query being formatted, for {@see SqlFormatter}: each one is
 * written once, next to the line it belonged to.
 *
 * A comment is "own line" when only whitespace separates it from the start of the
 * query or from the line of the token before it (`-- note` above a clause);
 * otherwise it follows that token on its line (`price, -- with VAT`).
 *
 * @internal
 */
final class Comments
{
    /** @var list<array{start: int, text: string, line: bool, ownLine: bool}> */
    private array $comments = [];

    /** @var array<int, true> indexes of comments already written */
    private array $claimed = [];

    /** @var list<Token> non-trivia tokens in source order */
    private array $tokens = [];

    /**
     * @param list<Token> $tokens every token of the query, trivia included
     */
    public function __construct(array $tokens)
    {
        $seenToken = false;
        $newline = false;
        foreach ($tokens as $token) {
            if ($token->type === TokenType::WHITESPACE) {
                $newline = $newline || str_contains($token->raw, "\n");
                continue;
            }
            if ($token->type === TokenType::COMMENT_LINE || $token->type === TokenType::COMMENT_BLOCK) {
                $this->comments[] = [
                    'start' => $token->position->offset,
                    'text' => rtrim($token->raw),
                    'line' => $token->type === TokenType::COMMENT_LINE,
                    'ownLine' => !$seenToken || $newline,
                ];
                // A line comment ends its line.
                $newline = $newline || $token->type === TokenType::COMMENT_LINE;
                continue;
            }
            if ($token->type === TokenType::EOF) {
                continue;
            }
            $this->tokens[] = $token;
            $seenToken = true;
            $newline = false;
        }
    }

    public function isEmpty(): bool
    {
        return $this->comments === [];
    }

    /**
     * The first token of one of `$types` that starts in `[$from, $to)`.
     */
    public function firstToken(int $from, int $to, TokenType ...$types): ?Token
    {
        foreach ($this->tokens as $token) {
            $offset = $token->position->offset;
            if ($offset >= $to) {
                break;
            }
            if ($offset >= $from && $token->isAnyOf(...$types)) {
                return $token;
            }
        }
        return null;
    }

    /**
     * Comments that start in `[$from, $to)` and were not taken yet, in source order;
     * they are taken now.
     *
     * @return list<array{start: int, text: string, line: bool, ownLine: bool}>
     */
    public function take(int $from, int $to): array
    {
        $taken = [];
        foreach ($this->comments as $index => $comment) {
            if (isset($this->claimed[$index]) || $comment['start'] < $from || $comment['start'] >= $to) {
                continue;
            }
            $this->claimed[$index] = true;
            $taken[] = $comment;
        }
        return $taken;
    }
}
