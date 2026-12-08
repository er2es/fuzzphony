<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

use Fuzzphony\Core\Exception\InvalidArgument;

/** @internal The only way a comparison operator reaches SQL text: a closed set, never a caller's string. */
enum Op: string
{
    case Eq = '=';
    case Ne = '<>';
    case Lt = '<';
    case Le = '<=';
    case Gt = '>';
    case Ge = '>=';

    public function sql(): string
    {
        return $this->value;
    }

    /** @throws InvalidArgument for anything outside the set */
    public static function fromSql(string $operator): self
    {
        return self::tryFrom($operator) ?? throw new InvalidArgument('Not a comparison operator.');
    }
}
