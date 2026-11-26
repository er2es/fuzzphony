<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IdType;

/**
 * @internal The SQL side of CompositeKey: the expressions that build a composite key from its part columns and take one apart,
 * byte for byte the same as CompositeKey::encode() / decode() in PHP. A NULL part makes the whole key NULL (never a shorter key).
 */
final class KeySql
{
    /** The encoded text of one part (an SQL expression of the part's column). */
    public static function encodePart(string $expression, IdType $type): string
    {
        return match ($type) {
            IdType::Int => sprintf('(%s)::bigint::text', $expression),
            IdType::Uuid => sprintf('(%s)::uuid::text', $expression),
            IdType::String => sprintf("replace(replace((%s)::text, '%%', '%%25'), '|', '%%7C')", $expression),
        };
    }

    /**
     * The key of the part expressions, in key order.
     *
     * @param list<string> $expressions one per part of $key
     */
    public static function encode(CompositeKey $key, array $expressions): string
    {
        $parts = [];
        foreach (array_values($key->parts) as $i => $type) {
            $parts[] = self::encodePart($expressions[$i], $type);
        }

        return '(' . implode(" || '|' || ", $parts) . ')';
    }

    /** The decoded text of one encoded part ($encoded: an SQL text expression, e.g. `p[1]` of string_to_array(key, '|')). */
    public static function decodePart(string $encoded): string
    {
        // %7C first: after the encoding every literal "%" is followed by "25", so a decoded "%" never forms a new "%7C"
        return sprintf("replace(replace(%s, '%%7C', '|'), '%%25', '%%')", $encoded);
    }
    /** The key of a document row: its part columns of the alias (`d."order_id"`, ...); NULL when a part is NULL. */
    public static function documentId(CompositeKey $key, string $alias = 'd'): string
    {
        return self::encode($key, self::columns($key, $alias));
    }

    /**
     * The typed parts of the keys in a text[] ($ids: an SQL expression), one row per key, in key order. A key with another number of
     * parts gives no row, a part that is not a canonical value of its type gives NULL (it matches nothing, never an error).
     */
    public static function decodedRows(CompositeKey $key, string $ids): string
    {
        $columns = [];
        foreach (array_values($key->parts) as $i => $type) {
            $part = sprintf('p.a[%d]', $i + 1);
            $columns[] = match ($type) {
                IdType::Int => sprintf(
                    "CASE WHEN %1\$s ~ '^-?[0-9]{1,19}\$' THEN CASE WHEN %1\$s::numeric BETWEEN -9223372036854775808 AND 9223372036854775807 THEN %1\$s::bigint END END",
                    $part,
                ),
                IdType::Uuid => sprintf("CASE WHEN %1\$s ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\$' THEN %1\$s::uuid END", $part),
                IdType::String => self::decodePart($part),
            };
        }

        return sprintf(
            "SELECT %s FROM unnest(%s) AS u(k) CROSS JOIN LATERAL (SELECT string_to_array(u.k, '|') AS a) AS p WHERE cardinality(p.a) = %d",
            implode(', ', $columns),
            $ids,
            $key->arity(),
        );
    }

    /** `(d.a, d.b) IN (the keys of $ids)`: the source rows of the keys, served by the source key's index. */
    public static function rowIn(CompositeKey $key, string $ids, string $alias = 'd'): string
    {
        return self::rowInColumns($key, self::columns($key, $alias), $ids);
    }

    /**
     * `(c.x, c.y) IN (the keys of $ids)` for other columns paired with the parts by position (a child table's `many.key`).
     *
     * @param list<string> $columns SQL of one column per part, in key order
     */
    public static function rowInColumns(CompositeKey $key, array $columns, string $ids): string
    {
        return sprintf('(%s) IN (%s)', implode(', ', $columns), self::decodedRows($key, $ids));
    }

    /** @return list<string> the quoted part columns of the alias, in key order */
    public static function columns(CompositeKey $key, string $alias = 'd'): array
    {
        return array_map(static fn(string $n): string => $alias . '.' . Sql::ident($n), $key->names());
    }
}
