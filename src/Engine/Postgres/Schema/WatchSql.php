<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Schema;

use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\Watch;
use Fuzzphony\Engine\Postgres\Sql\Ident;
use Fuzzphony\Engine\Postgres\Sql\KeySql;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal The pieces of a sync trigger / drain that depend on the shape of a key: the changed row's key (one column bound as
 * `:id`, or a composite watch key bound by name as `:order_id`) and the document ids a watch query returns (one column `a(doc_id)`,
 * or one column per part of a composite id, `a(fz_p1, fz_p2)`, encoded into the canonical text key). For a single column every
 * method returns the text the generator wrote before composite keys existed.
 */
final class WatchSql
{
    /** The watch query with the changed row's key column(s) of $record (`NEW`, `r`, `k`) in place of the placeholders. */
    public static function affected(Watch $watch, string $record): string
    {
        if ($watch->keyColumns === []) {
            return (string) preg_replace('/:id\b/', $record . '.' . Ident::quote($watch->keyColumn), $watch->affectedIds, 1);
        }

        // the placeholders the validator accepts: :<key column> (case-sensitive), never the second colon of a cast nor text in a literal
        return (string) preg_replace_callback(
            Watch::PLACEHOLDER,
            static fn(array $m): string => isset($m[1]) && in_array($m[1], $watch->keyColumns, true) ? $record . '.' . Ident::quote($m[1]) : $m[0],
            $watch->affectedIds,
        );
    }

    /** The alias of the rows a watch query returns: `a(doc_id)`, or one column per part of a composite id. */
    public static function documents(IndexDefinition $index, ?string $kind = null): string
    {
        $key = self::keyOf($index, $kind);

        return $key === null ? 'a(doc_id)' : sprintf('a(%s)', implode(', ', self::parts($key->arity())));
    }

    /** The rows of documents(): those with an id (every part of a composite id). */
    public static function present(IndexDefinition $index, ?string $kind = null): string
    {
        $key = self::keyOf($index, $kind);

        return $key === null ? 'a.doc_id IS NOT NULL' : implode(' AND ', array_map(static fn(string $p): string => 'a.' . $p . ' IS NOT NULL', self::parts($key->arity())));
    }

    /**
     * The text key of a row of documents(), `<kind>:` in front for a source of a multi-source index; $single: the expression of a
     * single id (the caller's cast).
     */
    public static function key(IndexDefinition $index, ?string $kind, string $single): string
    {
        $key = self::keyOf($index, $kind);
        $id = $key === null ? $single : KeySql::encode($key, array_map(static fn(string $p): string => 'a.' . $p, self::parts($key->arity())));

        return $kind === null ? $id : sprintf('%s || %s', Sql::string($kind . ':'), $id);
    }

    /** `$left.k = $right.k`, or the row compare of every column of a composite watch key. */
    public static function sameKey(Watch $watch, string $left, string $right): string
    {
        if ($watch->keyColumns === []) {
            return sprintf('%1$s.%3$s = %2$s.%3$s', $left, $right, Ident::quote($watch->keyColumn));
        }
        $columns = array_map(Ident::quote(...), $watch->keyColumns);

        return sprintf('(%s) = (%s)', implode(', ', array_map(static fn(string $c): string => $left . '.' . $c, $columns)), implode(', ', array_map(static fn(string $c): string => $right . '.' . $c, $columns)));
    }

    /** The composite id of the documents a watch of source $kind (null: the single source) refreshes; null for a single-column id. */
    public static function keyOf(IndexDefinition $index, ?string $kind): ?CompositeKey
    {
        return $kind !== null && $index->isMultiSource() ? $index->sourceNamed($kind)?->source->key : $index->compositeKey();
    }

    /** @return list<string> */
    private static function parts(int $arity): array
    {
        return array_map(static fn(int $i): string => 'fz_p' . $i, range(1, $arity));
    }
}
