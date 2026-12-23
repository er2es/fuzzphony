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
     * @param list<array{term: string, fields: list<string>, any?: bool, alike?: float}> $words  every word must be in one of its fields; term = an SQL
     *                                                                            expression or placeholder, written once per field; with
     *                                                                            `any` it holds words of letters and digits with a space
     *                                                                            between them, and one of them is enough; with `alike` a word of a typo-tolerant field
     *                                                                            that is at least so similar (0 to 1) is enough too
     * @param string                                                      $castTo the SQL type of the id (`text` for a composite id and for several sources)
     */
    public static function ids(IndexDefinition $index, Names $names, array $words, string $castTo): string
    {
        $conditions = [];
        foreach ($words as $word) {
            $norm = sprintf("nullif(%s(%s), '')", $names->normFunction($index->hasCjk()), $word['term']);
            if ($word['any'] ?? false) {
                // immutable functions of the parameter only: the planner sees the patterns, which a subquery would hide from it
                $pattern = sprintf("ANY (string_to_array('%%' || replace(%s, ' ', '%% %%') || '%%', ' '))", $norm);
            } else {
                // a word that is empty after normalisation is NULL here: LIKE NULL matches nothing, LIKE '%%' would match everything
                $pattern = $norm;
                foreach (['\\', '%', '_'] as $special) {
                    $pattern = sprintf('replace(%s, %s, %s)', $pattern, Sql::string($special), Sql::string('\\' . $special));
                }
                $pattern = "'%' || " . $pattern . " || '%'";
            }
            $fields = [];
            foreach ($word['fields'] as $field) {
                if ($index->field($field)?->contains !== true) {
                    throw new \LogicException(sprintf('"%s" is not a contains field of the index "%s".', $field, $index->name));
                }
                $fields[] = $names->fieldFuzzy($index, $field) . ' LIKE ' . $pattern;
                if (isset($word['alike']) && $index->field($field)->fuzzy) {
                    $fields[] = sprintf('%s.strict_word_similarity(%s, %s) >= %s', $names->extension(), $norm, $names->fieldFuzzy($index, $field), Sql::float($word['alike']));
                }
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
