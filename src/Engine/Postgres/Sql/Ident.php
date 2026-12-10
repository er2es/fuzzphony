<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Support\Identifier;

/** @internal A validated, quoted SQL identifier (one name or a dotted schema.name): the only way an identifier reaches SQL text. */
final readonly class Ident implements \Stringable
{
    /** PostgreSQL's identifier limit (NAMEDATALEN - 1), per part. */
    private const int MAX = 63;

    private function __construct(public string $name) {}

    /** @throws InvalidArgument for an empty part, a NUL byte or a part over 63 bytes */
    public static function of(string $name): self
    {
        foreach (explode('.', $name) as $part) {
            if ($part === '' || strlen($part) > self::MAX || str_contains($part, "\0")) {
                throw new InvalidArgument('Not a SQL identifier.');
            }
        }

        return new self($name);
    }

    /** Validate and quote in one step. */
    public static function quote(string $name): string
    {
        return self::of($name)->sql();
    }

    public function sql(): string
    {
        return Identifier::quote($this->name);
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->sql();
    }
}
