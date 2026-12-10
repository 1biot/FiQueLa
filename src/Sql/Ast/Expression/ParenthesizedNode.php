<?php

namespace FQL\Sql\Ast\Expression;

use FQL\Sql\Ast\HasSpan;
use FQL\Sql\Token\Position;
use FQL\Sql\Token\Span;

/**
 * An expression in parentheses: `(price - cost) * 1.21`, `-(a + b)`.
 *
 * Evaluates to its expression. It keeps the parentheses as written, so printing an
 * edited tree writes them where the user had them; the span covers both of them.
 * A tree built without it is printed with the parentheses precedence needs.
 */
final readonly class ParenthesizedNode implements ExpressionNode, HasSpan
{
    public function __construct(
        public ExpressionNode $expression,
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

    /**
     * The expression inside any number of parentheses.
     */
    public static function unwrap(ExpressionNode $node): ExpressionNode
    {
        while ($node instanceof self) {
            $node = $node->expression;
        }
        return $node;
    }
}
