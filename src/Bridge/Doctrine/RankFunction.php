<?php

declare(strict_types=1);

namespace Fuzzphony\Bridge\Doctrine;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\InputParameter;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/** @internal DQL: FUZZPHONY_RANK(entity.id, :ids), the position of the id in a PostgreSQL text array (see RankedIds). */
final class RankFunction extends FunctionNode
{
    private Node|string $id = '';
    private ?InputParameter $ids = null;

    #[\Override]
    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->id = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_COMMA);
        $this->ids = $parser->InputParameter();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    #[\Override]
    public function getSql(SqlWalker $sqlWalker): string
    {
        return sprintf('array_position(CAST(%s AS text[]), CAST(%s AS text))', $this->ids?->dispatch($sqlWalker), $sqlWalker->walkArithmeticPrimary($this->id));
    }
}
