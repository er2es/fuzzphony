<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Schema;

use Fuzzphony\Core\Definition\FieldDefinition;
use Fuzzphony\Core\Definition\IndexDefinition;

/**
 * @internal The open class of an index that has at least one `granted` field: the fields nobody needs a role for. A viewer who
 * holds none of the granted fields (a restricted one, see SearchQuery::$allowedFields) can only match against the open fields,
 * so its candidates are looked up in two indexes over the open fields alone, a trigram GIN over their `z_` columns joined and a
 * GIN over their `t_` columns joined, instead of in `fz` and `tsv` that hold the granted text too. A common word that sits in a
 * large granted field then costs the viewer nothing (it is not in these indexes), and nothing about a granted field's content
 * decides what the viewer finds: the lookup only has to find a superset of the allowed fields' own matches, which the per-field
 * recheck then decides, exactly as it does on `fz` / `tsv`. The trigram one is built only when a granted field is typo-tolerant
 * (else it would copy `fz`, see trigram()): such a viewer then looks its typos up in `fz` and its words in the open vector index.
 *
 * An index without a granted field has none of this: no extra index, no changed statement.
 *
 * The index of the `contains` fields (containsIndex()) has nothing to do with the granted fields: it is here because it is named, and
 * replaced when its fields change, like these.
 */
final readonly class OpenClass
{
    public const string TRIGRAM = 'open_fz';
    public const string VECTOR = 'open_tsv';
    /** The per-field indexes (fieldIndexes()) of the same two kinds, named apart from the open-class ones. */
    public const string FIELD_TRIGRAM = 'fld_fz';
    public const string FIELD_VECTOR = 'fld_tsv';
    /** The index of the `contains` fields: a trigram index over fields' own columns, so it ends like the per-field ones. */
    public const string CONTAINS = 'contains_' . self::FIELD_TRIGRAM;
    /** The end of an open-class or per-field index name: kind and the hash of the definition (a PostgreSQL regex too). */
    public const string NAME_TAIL = '(?:open|fld)_(?:fz|tsv)_[0-9a-f]{8}';

    /** @return list<FieldDefinition> the fields that are not granted, when the index has a granted field; else none */
    public static function fields(IndexDefinition $index): array
    {
        if (!array_any($index->fields, static fn(FieldDefinition $f): bool => $f->granted !== null)) {
            return [];
        }

        return array_values(array_filter($index->fields, static fn(FieldDefinition $f): bool => $f->granted === null));
    }

    /**
     * The expression the trigram index is over (`s.z_name || ' ' || s.z_category` with the alias `s.`, bare in the DDL), or null
     * when the index has no granted field, the open fields have no typo-tolerant one, or no granted field is typo-tolerant.
     *
     * In the last case the open fuzzy fields are every fuzzy field, the same text `fz` is built from (for a row the current
     * definition wrote, the same trigrams: pg_trgm ignores the separators), so the index would only copy `fz`; and, never smaller
     * than `fz`, it kept the gate (TextConfigCache::openClass()) off, so the viewer lost the open-class vector index too. The lookup
     * reads `fz` instead: a superset of the open fields' text (a row an earlier definition wrote may still hold a now-granted
     * field's text there until the reindex), and the recheck on the allowed fields' own columns decides the match, as it always did.
     */
    public static function trigram(IndexDefinition $index, Names $names, string $alias = ''): ?string
    {
        if (!array_any($index->fields, static fn(FieldDefinition $f): bool => $f->granted !== null && $f->fuzzy)) {
            return null;
        }
        $columns = array_map(
            static fn(FieldDefinition $f): string => $names->fieldFuzzy($index, $f->name, $alias),
            array_values(array_filter(self::fields($index), static fn(FieldDefinition $f): bool => $f->fuzzy)),
        );

        return self::joined($columns, " || ' ' || ");
    }

    /** The expression the vector index is over (the open fields' `t_` columns joined in the index's order), or null: see trigram(). */
    public static function vector(IndexDefinition $index, Names $names, string $alias = ''): ?string
    {
        return self::joined(array_map(static fn(FieldDefinition $f): string => $names->fieldVector($index, $f->name, $alias), self::fields($index)), ' || ');
    }

    /**
     * @return array<string, string> index name suffix => "USING ..." (what PostgresSchemaGenerator::indexes() adds). The suffix ends
     *                               with a short hash of the definition: when the granted fields change, the expected index has a new
     *                               name, so `CREATE INDEX ... IF NOT EXISTS` builds it instead of keeping an old body, and the old
     *                               one is stale (see PostgresSchemaGenerator::staleOpenClassIndexes())
     */
    public static function indexes(IndexDefinition $index, Names $names): array
    {
        $indexes = [];
        $trigram = self::trigram($index, $names);
        if ($trigram !== null) {
            $definition = sprintf('USING gin ((%s) %s.gin_trgm_ops)', $trigram, $names->extension());
            $indexes[self::TRIGRAM . '_' . hash('crc32b', $definition)] = $definition;
        }
        $vector = self::vector($index, $names);
        if ($vector !== null) {
            $definition = sprintf('USING gin ((%s))', $vector);
            $indexes[self::VECTOR . '_' . hash('crc32b', $definition)] = $definition;
        }

        return $indexes;
    }

    /**
     * @return array<string, string> the per-field indexes of an index with a granted field, for the viewer who holds some of the granted
     *                               fields and not all (a plain GIN over each field's `t_` column, a trigram GIN over each typo-tolerant
     *                               field's `z_` column, in the same expressions the lookups use, see FuzzyQueryCompiler::perField()):
     *                               each word is then looked up in the allowed fields' own columns instead of in `fz` / `tsv`, where a
     *                               common word of a hidden field would make it read every row. Same shape as indexes(), under
     *                               other names; one the open class already has (an index with one open field) is not repeated. None without a granted field.
     */
    public static function fieldIndexes(IndexDefinition $index, Names $names): array
    {
        return array_diff(self::fieldLookups($index, $names), self::indexes($index, $names));
    }

    /**
     * @return array<string, string> the index name suffix => "USING ..." of every index the per-field lookups read: fieldIndexes(), and the
     *                               open-class index where it is the same index (an index with one open field)
     */
    public static function fieldLookups(IndexDefinition $index, Names $names): array
    {
        if (!array_any($index->fields, static fn(FieldDefinition $f): bool => $f->granted !== null)) {
            return [];
        }
        $open = array_flip(self::indexes($index, $names));
        $indexes = [];
        $add = static function (string $kind, string $definition) use (&$indexes, $open): void {
            $suffix = $open[$definition] ?? $kind . '_' . hash('crc32b', $definition);
            $indexes[$suffix] = $definition;
        };
        foreach ($index->fields as $field) {
            $add(self::FIELD_VECTOR, sprintf('USING gin ((%s))', $names->fieldVector($index, $field->name, '')));
            if ($field->fuzzy) {
                $add(self::FIELD_TRIGRAM, sprintf('USING gin ((%s) %s.gin_trgm_ops)', $names->fieldFuzzy($index, $field->name, ''), $names->extension()));
            }
        }

        return $indexes;
    }

    /** @return array<string, string> the one index that finds any part of a word: a trigram GIN over the `z_` columns of all `contains` fields; none without such a field */
    public static function containsIndex(IndexDefinition $index, Names $names): array
    {
        $columns = array_map(static fn(FieldDefinition $f): string => $names->fieldFuzzy($index, $f->name, '') . ' ' . $names->extension() . '.gin_trgm_ops', $index->containsFields());
        $definition = sprintf('USING gin (%s)', implode(', ', $columns));

        return $columns === [] ? [] : [self::CONTAINS . '_' . hash('crc32b', $definition) => $definition];
    }

    /** @return array<string, string> indexes(), fieldIndexes() and containsIndex(): every index with a NAME_TAIL */
    public static function allIndexes(IndexDefinition $index, Names $names): array
    {
        return self::indexes($index, $names) + self::fieldIndexes($index, $names) + self::containsIndex($index, $names);
    }

    /** Whether an index name ends the way an open-class index's does (any length of name, see Names::indexName()); the same test everywhere. */
    public static function isOpenClassName(string $name): bool
    {
        return preg_match('/_' . self::NAME_TAIL . '$/', $name) === 1;
    }

    /** @return list<string> the names allIndexes() of this definition have now (none without a granted or a contains field) */
    public static function expectedNames(IndexDefinition $index, Names $names): array
    {
        return array_map(static fn(string $suffix): string => $names->indexName($index, $suffix), array_keys(self::allIndexes($index, $names)));
    }

    /** @param list<string> $columns */
    private static function joined(array $columns, string $glue): ?string
    {
        return $columns === [] ? null : implode($glue, $columns);
    }
}
