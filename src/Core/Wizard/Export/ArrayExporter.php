<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Wizard\Export;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Ranking\FuzzyMode;
use Fuzzphony\Core\Ranking\RankingProfile;
use Fuzzphony\Core\Ranking\Thresholds;

/**
 * @internal Definition -> the array shape read by ArrayDefinitionLoader (round-trips).
 * Defaults are omitted so the exported configuration stays short.
 */
final class ArrayExporter
{
    /** @return array<string, mixed> */
    public function export(IndexDefinition $index): array
    {
        $out = [];
        $source = $index->source;
        $out['source'] = array_filter([
            'table' => $source->table,
            'query' => $source->query,
            'id' => $source->key !== null ? $source->key->names() : ($source->idColumn !== 'id' ? $source->idColumn : null),
        ], static fn(mixed $v): bool => $v !== null);
        if ($source->key !== null) {
            $out['id_type'] = array_map(static fn(\Fuzzphony\Core\Definition\IdType $t): string => $t->value, $source->key->parts);
        } elseif ($index->idType->value !== 'int') {
            $out['id_type'] = $index->idType->value;
        }

        foreach ($index->fields as $field) {
            $options = array_filter([
                'weight' => $field->weight->value,
                'fuzzy' => $field->fuzzy ? true : null,
                'highlight' => $field->highlight ? null : false,
                'column' => $field->column,
                'granted' => $field->granted,
                'code' => $field->code ? true : null,
                'contains' => $field->contains ? true : null,
                'analyzer' => $field->isCjk() ? $field->analyzer->value : null,
                'many' => $field->many?->toArray(),
            ], static fn(mixed $v): bool => $v !== null);
            $out['fields'][$field->name] = count($options) === 1 ? $field->weight->value : $options;
        }
        foreach ($index->filters as $filter) {
            $out['filters'][$filter->name] = $filter->column === null && $filter->many === null ? $filter->type->value : array_filter(['type' => $filter->type->value, 'column' => $filter->column, 'many' => $filter->many?->toArray()], static fn(mixed $v): bool => $v !== null);
        }
        foreach ($index->watches as $watch) {
            $out['watch'][$watch->table] = $watch->keyColumn === 'id' && $watch->keyColumns === [] && $watch->columns === null
                ? $watch->affectedIds
                : array_filter([
                    'ids' => $watch->affectedIds,
                    'key' => $watch->keyColumns !== [] ? $watch->keyColumns : ($watch->keyColumn !== 'id' ? $watch->keyColumn : null),
                    'columns' => $watch->columns,
                ], static fn(mixed $v): bool => $v !== null);
        }

        if ($index->sync !== SyncMode::Queue) {
            $out['sync'] = $index->sync->value;
        }
        if ($index->triggerLevel !== TriggerLevel::Statement) {
            $out['trigger_level'] = $index->triggerLevel->value;
        }
        $out['language'] = $index->text->language;
        if (!$index->text->unaccent) {
            $out['unaccent'] = false;
        }
        if ($index->boostColumn !== null) {
            $out['boost'] = $index->boostColumn;
        }
        if ($index->recencyColumn !== null) {
            $out['recency'] = $index->recencyColumn;
        }
        if ($index->tenant !== null) {
            $out['tenant'] = $index->tenant;
        }
        if (!$index->log) {
            $out['log'] = false;
        }
        if ($index->returnable !== [] || $index->returnableAs !== []) {
            $out['returnable'] = $index->returnableAs === [] ? $index->returnable : [...array_combine($index->returnable, $index->returnable), ...$index->returnableAs];
        }
        if (!$index->synonyms->isEmpty()) {
            $out['synonyms'] = $index->synonyms->toEntries();
        }

        $defaults = new RankingProfile()->toArray();
        foreach ($index->profiles as $name => $profile) {
            $diff = array_filter($profile->toArray(), static fn(mixed $v, string $k): bool => $v !== $defaults[$k], ARRAY_FILTER_USE_BOTH);
            if ($name !== 'default' || $diff !== []) {
                $out['profiles'][$name] = $diff;
            }
        }

        $thresholds = $this->thresholds($index->thresholds);
        if ($thresholds !== []) {
            $out['thresholds'] = $thresholds;
        }

        return $out;
    }

    /** @return array<string, mixed> only the options that differ from the default, per group */
    private function thresholds(Thresholds $t): array
    {
        $default = new Thresholds()->toArray();
        $out = [];
        foreach ($t->toArray() as $group => $options) {
            foreach ($options as $key => $value) {
                if ($value !== $default[$group][$key]) {
                    $out[$group][$key] = $value instanceof FuzzyMode ? $value->value : $value;
                }
            }
        }

        return $out;
    }
}
