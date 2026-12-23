<?php

declare(strict_types=1);

namespace Fuzzphony\Bridge\Doctrine;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\InputParameter;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;
use Doctrine\ORM\QueryBuilder;

/**
 * @internal DQL: `entity.id = FUZZPHONY_MATCH('<key>', :a, :b)`, the rows a query of the index selects: `id = ANY (SELECT ...)`, which
 * PostgreSQL plans as a semi join. The SQL is generated code, never user input; `{0}`, `{1}` in it stand for the parameters. The DQL names
 * it by its hash: Doctrine's lexer fails on a string of many kilobytes, and its query cache keeps the finished SQL under that name.
 */
final class MatchFunction extends FunctionNode
{
    private const string NAME = 'FUZZPHONY_MATCH';

    /** @var array<string, string> the SQL by its hash; as many as there are forms of a search (index, fields, number of words) */
    private static array $statements = [];

    private string $sql = '';

    /** @var list<InputParameter> */
    private array $parameters = [];

    /**
     * The DQL condition "the id is one the query selects".
     *
     * @param string       $sql        a SELECT of ids with `{parameter}` where a value belongs
     * @param list<string> $parameters the names of the DQL parameters it uses
     */
    public static function condition(QueryBuilder $query, string $id, string $sql, array $parameters): string
    {
        $query->getEntityManager()->getConfiguration()->addCustomStringFunction(self::NAME, self::class);
        $sql = strtr($sql, array_combine(array_map(static fn(string $p): string => '{' . $p . '}', $parameters), array_map(static fn(int $n): string => '{' . $n . '}', array_keys($parameters))));

        self::$statements[$key = hash('xxh128', $sql)] = $sql;

        return sprintf("%s = %s('%s'%s)", $id, self::NAME, $key, implode('', array_map(static fn(string $p): string => ', :' . $p, $parameters)));
    }

    #[\Override]
    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $parser->match(TokenType::T_STRING);
        $key = (string) $parser->getLexer()->token?->value;
        $this->sql = self::$statements[$key] ?? throw new \LogicException(sprintf('%s() is written by Fuzzphony: "%s" is no search of this process.', self::NAME, $key));
        while ($parser->getLexer()->isNextToken(TokenType::T_COMMA)) {
            $parser->match(TokenType::T_COMMA);
            $this->parameters[] = $parser->InputParameter();
        }
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    #[\Override]
    public function getSql(SqlWalker $sqlWalker): string
    {
        // every place gets its own positional parameter, in the order of the SQL
        return sprintf('ANY (%s)', preg_replace_callback('/\{(\d+)\}/', fn(array $m): string => $this->parameters[(int) $m[1]]->dispatch($sqlWalker), $this->sql));
    }
}
