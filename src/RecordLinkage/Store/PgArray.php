<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Store;

use Fuzzphony\Core\Support\Coerce;

/**
 * @internal A PostgreSQL array literal of scalars and NULLs (bound as one parameter, cast in the statement). For ints and strings the output
 * equals Sql::arrayLiteral(); null, bool and float are the dedupe task's superset.
 */
final class PgArray
{
    /** @param array<array-key, mixed> $values */
    public static function of(array $values): string
    {
        return '{' . implode(',', array_map(static fn(mixed $v): string => match (true) {
            $v === null => 'NULL',
            is_bool($v) => $v ? 't' : 'f',
            is_int($v) => (string) $v,
            is_float($v) => sprintf('%.17g', $v),
            default => '"' . addcslashes(Coerce::str($v), '"\\') . '"',
        }, array_values($values))) . '}';
    }
}
