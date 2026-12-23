<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Schema;

use Fuzzphony\Core\Definition\FieldDefinition;
use Fuzzphony\Core\Definition\FilterDefinition;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\IndexSource;
use Fuzzphony\Core\Definition\Watch;

/**
 * @internal What fuzzphony_meta records about a definition. The definition hash covers what shapes
 * the DDL (written by schema --apply, compared by the doctor); the documents hash covers what shapes
 * the stored documents (written by a full reindex). Ranking settings shape neither.
 */
final class Fingerprint
{
    public static function definition(IndexDefinition $index): string
    {
        return self::hash([
            'source' => self::source($index),
            'fields' => self::fields($index),
            'filters' => self::filters($index),
            'id_type' => $index->idType->value,
            'watches' => array_map(self::watch(...), $index->watches),
            ...($index->isMultiSource() ? ['sources_watches' => array_map(static fn(IndexSource $s): array => array_map(self::watch(...), $s->watches), $index->sources)] : []),
            'sync' => $index->sync->value,
            'trigger_level' => $index->triggerLevel->value,
            'text' => [$index->text->language, $index->text->unaccent],
            'boost' => $index->boostColumn,
            'recency' => $index->recencyColumn,
            'tenant' => $index->tenant,
        ] + self::granted($index) + self::returnable($index) + self::key($index));
    }

    public static function documents(IndexDefinition $index): string
    {
        return self::hash([
            'source' => self::source($index),
            'fields' => self::fields($index, true),
            'filters' => self::filters($index),
            'text' => [$index->text->language, $index->text->unaccent],
            'boost' => $index->boostColumn,
            'recency' => $index->recencyColumn,
            // documents built for an older sidecar layout never match
            'layout' => PostgresSchemaGenerator::LAYOUT_VERSION,
        ] + self::key($index));
    }

    /**
     * A watch; a composite watch key appends its columns, so the hash of every watch keyed by one column stays what it was.
     *
     * @return list<mixed>
     */
    private static function watch(Watch $w): array
    {
        return $w->keyColumns === [] ? [$w->table, $w->affectedIds, $w->keyColumn, $w->columns] : [$w->table, $w->affectedIds, $w->keyColumn, $w->columns, $w->keyColumns];
    }

    /**
     * The parts and types of a composite id (of the index, or of each source that has one): absent when no id is composite, so the
     * hash of every such index stays what it was.
     *
     * @return array{key?: array<string, array<string, string>>}
     */
    private static function key(IndexDefinition $index): array
    {
        $keys = [];
        foreach ($index->isMultiSource() ? $index->sources : [new IndexSource($index->name, $index->source)] as $source) {
            if ($source->source->key !== null) {
                $keys[$source->name] = array_map(static fn(IdType $t): string => $t->value, $source->source->key->parts);
            }
        }

        return $keys === [] ? [] : ['key' => $keys];
    }

    /** The shared objects (queue, normaliser, text configurations) depend only on where they live. */
    public static function shared(Names $names): string
    {
        return self::hash(['schema' => $names->schema, 'extension_schema' => $names->extensionSchema]);
    }

    /** @return array{string|null, string|null, string} */
    private static function source(IndexDefinition $index): array
    {
        if ($index->isMultiSource()) {
            return [null, json_encode(array_map(static fn(IndexSource $s): array => [$s->name, $s->source->table, $s->source->query, $s->source->idColumn, $s->entityClass, $s->idType->value], $index->sources), JSON_THROW_ON_ERROR), ''];
        }

        return [$index->source->table, $index->source->query, $index->source->idColumn];
    }

    /**
     * @param bool $forDocuments the documents hash leaves a many field's rank out (it changes no stored document)
     *
     * @return list<list<mixed>>
     */
    private static function fields(IndexDefinition $index, bool $forDocuments = false): array
    {
        return array_map(static fn(FieldDefinition $f): array => [...($f->many !== null ? [$f->name, $f->column(), $f->weight->value, $f->fuzzy, $forDocuments ? $f->many->documentsFingerprint() : $f->many->fingerprint()] : ($f->code ? [$f->name, $f->column(), $f->weight->value, $f->fuzzy, true] : [$f->name, $f->column(), $f->weight->value, $f->fuzzy])), ...($f->isCjk() ? ['analyzer:' . $f->analyzer->value] : []), ...($f->contains ? ['contains'] : [])], $index->fields);
    }

    /**
     * Which fields are granted (they decide whether the open-class indexes exist, OpenClass). Absent for an index without one, so the
     * hash of every such index stays what it was.
     *
     * @return array{granted?: list<string>}
     */
    private static function granted(IndexDefinition $index): array
    {
        $granted = array_values(array_map(
            static fn(FieldDefinition $f): string => $f->name,
            array_filter($index->fields, static fn(FieldDefinition $f): bool => $f->granted !== null),
        ));

        return $granted === [] ? [] : ['granted' => $granted];
    }

    /**
     * The returnable columns (what SearchBuilder::with() may return): absent for an index without any, so the hash of every such index
     * stays what it was.
     *
     * @return array<string, mixed>
     */
    private static function returnable(IndexDefinition $index): array
    {
        if ($index->isMultiSource()) {
            $each = [];
            $as = [];
            foreach ($index->sources as $source) {
                if ($source->returnable !== []) {
                    $each[$source->name] = $source->returnable;
                }
                if ($source->returnableAs !== []) {
                    $as[$source->name] = $source->returnableAs;
                }
            }

            return ($each === [] ? [] : ['returnable' => $each]) + ($as === [] ? [] : ['returnable_as' => $as]);
        }

        return ($index->returnable === [] ? [] : ['returnable' => $index->returnable]) + ($index->returnableAs === [] ? [] : ['returnable_as' => $index->returnableAs]);
    }

    /** @return list<list<mixed>> */
    private static function filters(IndexDefinition $index): array
    {
        return array_map(static fn(FilterDefinition $f): array => $f->many !== null ? [$f->name, $f->column(), $f->type->value, $f->many->fingerprint()] : [$f->name, $f->column(), $f->type->value], $index->filters);
    }

    /** @param array<string, mixed> $parts */
    private static function hash(array $parts): string
    {
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }
}
