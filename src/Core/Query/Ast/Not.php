<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Query\Ast;

/** @internal AST node: negates its child node. */
final readonly class Not implements Node
{
    public function __construct(public Node $node) {}

    #[\Override]
    public function __toString(): string
    {
        return 'NOT ' . $this->node;
    }
}
