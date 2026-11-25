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
}
