<?php

namespace FQL\Sql\Ast\Expression;

use FQL\Sql\Ast\HasSpan;
use FQL\Sql\Token\Position;
use FQL\Sql\Token\Span;

/**
 * A negated expression: `-price`, `-(a + b)`, `-SUM(price)`. NULL stays NULL.
 *
 * A minus before a number is part of the number (`-1` is a {@see LiteralNode}).
 */
final readonly class UnaryMinusNode implements ExpressionNode, HasSpan
{
    public function __construct(
        public ExpressionNode $operand,
        public Position $position,
        public ?Span $span = null
    ) {
    }

    public function position(): Position
    {
        return $this->position;
    }

    public function span(): ?Span
    {
        return $this->span;
    }
}
