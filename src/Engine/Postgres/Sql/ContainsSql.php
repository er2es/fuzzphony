<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Engine\Postgres\Schema\Names;

/**
 * @internal The documents that contain a piece of text, in the middle of a word too: LIKE '%part%' on the normalised text of the `contains`
 * fields, answered from their trigram index (OpenClass::containsIndex()).
 */
final class ContainsSql
{
    /**
     * A SELECT of the ids of the documents that have every word. Both sides are normalised (no accents, lower case, any run of signs is
     * one space), so a word that is only signs finds nothing. A word of fewer than three letters is found too, but the index does not help.
     *
     * @param list<array{term: string, fields: list<string>, any?: bool}> $words  every word must be in one of its fields; term = an SQL
     *                                                                            expression or placeholder, written once per field (with
     *                                                                            `any` a text[], of which one is enough); fields = contains fields
     * @param string                                                      $castTo the SQL type of the id (`text` for a composite id and for several sources)
     */
    public static function ids(IndexDefinition $index, Names $names, array $words, string $castTo): string
    {
        $conditions = [];
        foreach ($words as $word) {
            $any = $word['any'] ?? false;
            // a word that is empty after normalisation is NULL here: LIKE NULL matches nothing, LIKE '%%' would match everything
            $pattern = sprintf("nullif(%s(%s), '')", $names->normFunction($index->hasCjk()), $any ? 'a.word' : $word['term']);
            foreach (['\\', '%', '_'] as $special) {
                $pattern = sprintf('replace(%s, %s, %s)', $pattern, Sql::string($special), Sql::string('\\' . $special));
            }
            $pattern = "'%' || " . $pattern . " || '%'";
            if ($any) {
                $pattern = sprintf('ANY (ARRAY(SELECT %s FROM unnest(%s) AS a(word)))', $pattern, $word['term']);
            }
            $fields = [];
            foreach ($word['fields'] as $field) {
                if ($index->field($field)?->contains !== true) {
                    throw new \LogicException(sprintf('"%s" is not a contains field of the index "%s".', $field, $index->name));
                }
                $fields[] = $names->fieldFuzzy($index, $field) . ' LIKE ' . $pattern;
            }
            $conditions[] = $fields === [] ? '(false)' : '(' . implode(' OR ', $fields) . ')';
        }

        return sprintf(
            'SELECT CAST(s.id AS %s) FROM %s AS s WHERE %s',
            $castTo,
            $names->sidecar($index),
            $conditions === [] ? 'false' : implode(' AND ', $conditions),
        );
    }
}
