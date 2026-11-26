<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\ManyValues;
use Fuzzphony\Engine\Postgres\Schema\Types;

/**
 * @internal The canonical "document" SELECT with stable aliases:
 *   fz_id, fld_<field>, flt_<filter>, fz_boost, fz_recency
 * The source (table or user query) is wrapped as a subquery so the planner can push
 * "fz_id = ANY(...)" down into it.
 */
final class DocumentSql
{
    /**
     * @param string|null $ids SQL of a text[] with stored keys: a composite id pushes them down as a row compare on the source's key columns; a multi-source index pushes each kind's part down into its own
     *                         branch (`WHERE id = ANY(...)` on the source's key), so a lookup by ids never scans another source.
     *                         Ignored for a single-source, single-column index (the caller filters `fz_id` itself, as before).
     * @param array<string, \Closure(string): string> $text for a many field: the SQL that replaces its joined text, given the SQL of the
     *                                                    source row's id (the highlight reads the best matching value instead)
     * @param bool $canonical a key of $ids not in its canonical spelling finds no row (see KeySql::decodedRows()): every document
     *                        found has one of $ids as its fz_id, so the caller needs no `fz_id = ANY(...)` filter (composite and multi-source ids)
     */
    public static function select(IndexDefinition $index, ?string $ids = null, array $text = [], bool $canonical = false): string
    {
        if ($index->isMultiSource()) {
            return self::multi($index, $ids, $canonical);
        }
        $key = $index->source->key;
        $columns = [($key === null ? 'd.' . Sql::ident($index->source->idColumn) : KeySql::documentId($key)) . ' AS fz_id'];
        foreach ($index->fields as $field) {
            $columns[] = ($field->many !== null ? (isset($text[$field->name]) ? $text[$field->name]($key === null ? 'd.' . Sql::ident($index->source->idColumn) : KeySql::documentId($key)) : self::manyText($index, $field->many)) : 'd.' . Sql::ident($field->column())) . ' AS ' . Sql::ident('fld_' . $field->name);
        }
        foreach ($index->filters as $filter) {
            $columns[] = ($filter->many !== null ? self::manyArray($index, $filter->many) : 'd.' . Sql::ident($filter->column())) . ' AS ' . Sql::ident('flt_' . $filter->name);
        }
        if ($index->boostColumn !== null) {
            $columns[] = 'd.' . Sql::ident($index->boostColumn) . ' AS fz_boost';
        }
        if ($index->recencyColumn !== null) {
            $columns[] = 'd.' . Sql::ident($index->recencyColumn) . ' AS fz_recency';
        }

        // a composite id: the keys of $ids are looked up by the source's key columns (a row-IN its composite index serves)
        $where = $key !== null && $ids !== null ? "\nWHERE " . KeySql::rowIn($key, $ids, canonical: $canonical) : '';

        return sprintf("SELECT %s\nFROM (%s) AS d%s", implode(', ', $columns), self::raw($index), $where);
    }

    /**
     * The documents of a multi-source index: one branch per source, each aliasing the source's columns to the common fields, with the
     * stored key `<kind>:<id>` as fz_id plus fz_kind and fz_src (the sidecar's kind and src_id columns). Columns are cast to the types
     * the branches must share (fields to text, filters to their type).
     */
    private static function multi(IndexDefinition $index, ?string $ids, bool $canonical = false): string
    {
        $branches = [];
        foreach ($index->activeSources() as $one) {
            $key = $one->source->key;
            // a composite source: its canonical text key (`<kind>:10|2` is stored, `10|2` is its src_id)
            $id = $key === null ? 'd.' . Sql::ident($one->source->idColumn) : KeySql::documentId($key);
            $columns = [
                sprintf('%s || %s::text AS fz_id', Sql::string($one->name . ':'), $id),
                Sql::string($one->name) . '::text AS fz_kind',
                $id . '::text AS fz_src',
            ];
            foreach ($index->fields as $field) {
                $columns[] = 'd.' . Sql::ident($field->column()) . '::text AS ' . Sql::ident('fld_' . $field->name);
            }
            foreach ($index->filters as $filter) {
                $columns[] = 'd.' . Sql::ident($filter->column()) . '::' . Types::filter($filter->type) . ' AS ' . Sql::ident('flt_' . $filter->name);
            }
            if ($index->boostColumn !== null) {
                $columns[] = 'd.' . Sql::ident($index->boostColumn) . '::double precision AS fz_boost';
            }
            if ($index->recencyColumn !== null) {
                $columns[] = 'd.' . Sql::ident($index->recencyColumn) . '::timestamptz AS fz_recency';
            }
            $where = '';
            if ($ids !== null && $key !== null) {
                $prefix = $one->name . ':';
                $where = "
WHERE " . KeySql::rowIn($key, sprintf('ARRAY(SELECT substr(u.k, %d) FROM unnest(%s) AS u(k) WHERE starts_with(u.k, %s))', strlen($prefix) + 1, $ids, Sql::string($prefix)), canonical: $canonical);
            } elseif ($ids !== null) {
                $prefix = $one->name . ':';
                $cast = match ($one->idType) {
                    IdType::Int => '::bigint',
                    IdType::Uuid => '::uuid',
                    IdType::String => '',
                };
                $where = sprintf(
                    "
WHERE %s%s = ANY (ARRAY(SELECT substr(u.k, %d)%s FROM unnest(%s) AS u(k) WHERE starts_with(u.k, %s)%s))",
                    $id,
                    $one->idType === IdType::String ? '::text' : '',
                    strlen($prefix) + 1,
                    $cast,
                    $ids,
                    Sql::string($prefix),
                    // canonical: `o:007` (or an upper-case uuid) would find the document `o:7`, whose stored key is another one
                    $canonical && $cast !== '' ? sprintf(' AND substr(u.k, %1$d)%2$s::text = substr(u.k, %1$d)', strlen($prefix) + 1, $cast) : '',
                );
            }
            $branches[] = sprintf("SELECT %s
FROM (%s) AS d%s", implode(', ', $columns), $one->source->query ?? 'SELECT * FROM ' . Sql::ident((string) $one->source->table), $where);
        }

        return implode("
UNION ALL
", array_map(static fn(string $b): string => '(' . $b . ')', $branches));
    }

    /**
     * The first `limit` non-null values of a document's child rows, in the order every part of the many machinery uses: the value
     * as text, then the child's primary key. (A field's text is these values joined with a space; the values table stores them
     * with their position `ord` in this order.)
     *
     * @return string SQL of a subquery returning the columns v (text) and pk, correlated to the document alias `d`
     */
    public static function manyRows(IndexDefinition $index, ManyValues $many, string $document = 'd'): string
    {
        $key = $index->compositeKey();
        if ($key !== null) {
            // a composite id: the child's key columns pair with the id parts by position; a tie-breaker of several columns is a row value
            $ids = array_map(static fn(string $c): string => 'c.' . Sql::ident($c), $many->idColumns());
            $match = array_map(static fn(string $c, string $part): string => sprintf('c.%s = %s.%s', Sql::ident($c), $document, Sql::ident($part)), $many->keyColumns(), $key->names());

            return sprintf(
                'SELECT c.%1$s::text AS v, %2$s AS pk FROM %3$s AS c WHERE %4$s AND c.%1$s IS NOT NULL ORDER BY c.%1$s::text, %5$s LIMIT %6$d',
                Sql::ident($many->column),
                count($ids) === 1 ? $ids[0] : 'ROW(' . implode(', ', $ids) . ')',
                Sql::ident($many->from),
                implode(' AND ', $match),
                implode(', ', $ids),
                $many->limit,
            );
        }

        return sprintf(
            'SELECT c.%1$s::text AS v, c.%2$s AS pk FROM %3$s AS c WHERE c.%4$s = %5$s.%6$s AND c.%1$s IS NOT NULL ORDER BY c.%1$s::text, c.%2$s LIMIT %7$d',
            Sql::ident($many->column),
            Sql::ident($many->idColumns()[0]),
            Sql::ident($many->from),
            Sql::ident($many->keyColumns()[0]),
            $document,
            Sql::ident($index->source->idColumn),
            $many->limit,
        );
    }

    /** A many field's text: its values in order, one space between them. */
    public static function manyText(IndexDefinition $index, ManyValues $many): string
    {
        return sprintf("(SELECT string_agg(m.v, ' ' ORDER BY m.v, m.pk) FROM (%s) AS m)", self::manyRows($index, $many));
    }

    /** A many filter's value: the distinct values as a text[] (empty when there are none), so "any of them" is array containment. */
    private static function manyArray(IndexDefinition $index, ManyValues $many): string
    {
        return sprintf(
            "coalesce((SELECT array_agg(m.v ORDER BY m.v) FROM (SELECT DISTINCT x.v FROM (%s) AS x) AS m), '{}'::text[])",
            self::manyRows($index, $many),
        );
    }

    /** The untouched source: the user's query or the whole table. */
    public static function raw(IndexDefinition $index): string
    {
        return $index->source->query ?? 'SELECT * FROM ' . Sql::ident((string) $index->source->table);
    }
}
