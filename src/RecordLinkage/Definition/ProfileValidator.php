<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Definition\FieldDefinition;
use Fuzzphony\Core\Definition\FilterDefinition;
use Fuzzphony\Core\Definition\FilterType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Scoring\Model;

/**
 * @internal (experimental) What a profile needs from the index and the locale packs, and what a trained model needs from the profile.
 * Everything the model reads is in the sidecar: a compared name is a fuzzy field (text comparators read z_<field>) or a filter.
 */
final class ProfileValidator
{
    /**
     * @param list<string> $localePaths
     * @param list<string> $indexNames the known indexes, for the hint when $index is null
     *
     * @return list<string> the problems, empty when the profile is sound
     */
    public static function problems(ProfileDefinition $profile, ?IndexDefinition $index, array $localePaths = [], array $indexNames = []): array
    {
        $problems = [];
        try {
            $pack = PackLoader::load($profile->locales, $localePaths);
            $schemes = new IdSchemes($pack);
            foreach ($profile->compare as $field => $spec) {
                if ($spec->type === Comparator::IDENTIFIER) {
                    try {
                        $schemes->get($spec->scheme ?? 'generic');
                    } catch (InvalidDefinition $e) {
                        array_push($problems, ...array_map(static fn(string $v): string => sprintf('compare.%s: %s', $field, $v), $e->violations));
                    }
                }
            }
        } catch (InvalidDefinition $e) {
            array_push($problems, ...array_map(static fn(string $v): string => $e->index . ': ' . $v, $e->violations));
        }
        if ($index === null) {
            return array_merge($problems, [sprintf('the index "%s" does not exist%s', $profile->index, ProfileDefinition::hint($profile->index, $indexNames))]);
        }

        return array_merge($problems, self::indexProblems($profile, $index));
    }

    /**
     * @param array<string, Working> $comparators field => comparator of the profile
     *
     * @return list<string> a model whose fields or levels the profile does not have (a stale weights version, a hand-edited table)
     */
    public static function modelProblems(array $comparators, Model $model): array
    {
        $problems = [];
        foreach ($model->params as $field => $levels) {
            $field = (string) $field;
            if (!isset($comparators[$field])) {
                $problems[] = sprintf('the model has field "%s", the profile does not%s', $field, ProfileDefinition::hint($field, array_map(strval(...), array_keys($comparators))));
                continue;
            }
            $known = $comparators[$field]->levels();
            foreach (array_keys($levels) as $level) {
                if (!in_array($level, $known, true) || $level === Comparison::MISSING) {
                    $problems[] = sprintf('field "%s": unknown level "%s"%s; levels: %s', $field, $level, ProfileDefinition::hint((string) $level, $known), implode(', ', $known));
                }
            }
            foreach ($known as $level) {
                if ($level !== Comparison::MISSING && !isset($levels[$level])) {
                    $problems[] = sprintf('field "%s": the model has no m/u for level "%s"', $field, $level);
                }
            }
        }
        foreach (array_keys($comparators) as $field) {
            if (!isset($model->params[$field])) {
                $problems[] = sprintf('the profile compares "%s", the model has no parameters for it', $field);
            }
        }

        return $problems;
    }

    /**
     * @param array<string, string> $current the profile's comparator hashes now (Weights::hashes())
     * @param array<string, string> $trained the ones stored with the weights
     *
     * @return list<string> the fields whose comparator changed since the training (kind, options, levels or the profile's locales)
     */
    public static function hashProblems(array $current, array $trained): array
    {
        $problems = [];
        foreach ($current as $field => $hash) {
            if (($trained[$field] ?? null) !== $hash) {
                $problems[] = sprintf('field "%s": the comparator changed since the training', $field);
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function indexProblems(ProfileDefinition $profile, IndexDefinition $index): array
    {
        $problems = [];
        $fuzzy = array_map(static fn(FieldDefinition $f): string => $f->name, $index->fuzzyFields());
        $filters = array_map(static fn(FilterDefinition $f): string => $f->name, $index->filters);
        foreach ($profile->compare as $name => $spec) {
            $field = $index->field($name);
            $filter = array_find($index->filters, static fn(FilterDefinition $f): bool => $f->name === $name);
            $where = sprintf('compare.%s', $name);
            if (($field ?? $filter)?->many !== null) {
                $problems[] = sprintf('%s: "%s" is a many field/filter; linkage compares one value per row', $where, $name);
            }
            if ($field?->granted !== null) {
                $problems[] = sprintf('%s: "%s" has granted: restricted identifiers belong in a separate index, linkage uses only what the searcher may see', $where, $name);
            }
            $problem = match (true) {
                in_array($spec->type, Comparator::TEXT_TYPES, true) => self::textProblem($spec, $name, $field, $filter, $index, $fuzzy),
                $spec->type === Comparator::DATE => self::dateProblem($name, $field, $filter, $index),
                default => $field !== null && !$field->fuzzy ? sprintf('"%s" is not fuzzy: add fuzzy: true, or compare a filter', $name) : ($field === null && $filter === null ? self::unknown($name, $index, [...$fuzzy, ...$filters]) : null),
            };
            if ($problem !== null) {
                $problems[] = sprintf('%s: %s', $where, $problem);
            }
            if ($spec->alsoAgainst !== null && $index->field($spec->alsoAgainst)?->granted !== null) {
                $problems[] = sprintf('%s: alsoAgainst "%s" has granted: restricted identifiers belong in a separate index, linkage uses only what the searcher may see', $where, $spec->alsoAgainst);
            }
            if ($spec->alsoAgainst !== null && !in_array($spec->alsoAgainst, $fuzzy, true)) {
                $problems[] = sprintf('%s: alsoAgainst "%s" is not a fuzzy field of index "%s"%s', $where, $spec->alsoAgainst, $index->name, ProfileDefinition::hint($spec->alsoAgainst, $fuzzy));
            }
        }

        array_push($problems, ...self::goldenProblems($profile, $index));

        return $problems;
    }

    /**
     * The golden record reads one field's own values per rule (spec 6.6): a rule of a field needs what it reads (a recency column, several
     * sources) and nothing a restricted viewer may not see, so the golden record of such a viewer is a function of visible data only.
     *
     * @return list<string>
     */
    private static function goldenProblems(ProfileDefinition $profile, IndexDefinition $index): array
    {
        $golden = $profile->dedupe?->golden;
        if ($golden === null) {
            return [];
        }
        $problems = [];
        foreach ($golden->fields as $name => $chain) {
            $where = sprintf('dedupe.golden.fields.%s', $name);
            if ($index->field($name) === null) {
                $problems[] = sprintf('%s: "%s" is not a field of index "%s"%s', $where, $name, $index->name, ProfileDefinition::hint($name, array_map(static fn(FieldDefinition $f): string => $f->name, $index->fields)));
            }
            if (in_array(Golden::SOURCE_PRIORITY, $chain, true) && !$index->isMultiSource()) {
                $problems[] = sprintf('%s: source_priority needs a multi-source index (it orders the sources)', $where);
            }
            if (in_array(Golden::MOST_RECENT, $chain, true) && $index->recencyColumn === null) {
                $problems[] = sprintf('%s: most_recent needs a recency column on index "%s"', $where, $index->name);
            }
        }
        foreach ($golden->recentFilters as $name => $filter) {
            $where = sprintf('dedupe.golden.recent_filters.%s', $name);
            if ($index->field($name) === null) {
                $problems[] = sprintf('%s: "%s" is not a field of index "%s"', $where, $name, $index->name);
            }
            if ($index->field($filter['field']) === null) {
                $problems[] = sprintf('%s: the filter field "%s" is not a field of index "%s"%s', $where, $filter['field'], $index->name, ProfileDefinition::hint($filter['field'], array_map(static fn(FieldDefinition $f): string => $f->name, $index->fields)));
            }
            if ($index->recencyColumn === null) {
                $problems[] = sprintf('%s: most_recent needs a recency column on index "%s"', $where, $index->name);
            }
        }
        // the recency column decides for every viewer: it must not be a column a field restricts
        if ($index->recencyColumn !== null && array_any($index->fields, static fn(FieldDefinition $f): bool => $f->granted !== null && $f->column() === $index->recencyColumn)) {
            $problems[] = sprintf('dedupe.golden: the recency column "%s" of index "%s" is also a granted field: the golden record would reveal it', $index->recencyColumn, $index->name);
        }

        return $problems;
    }

    /** @param list<string> $fuzzy */
    private static function textProblem(Comparator $spec, string $name, ?FieldDefinition $field, ?FilterDefinition $filter, IndexDefinition $index, array $fuzzy): ?string
    {
        if ($field === null) {
            return $filter !== null
                ? sprintf('%s reads the normalised text of a fuzzy field, "%s" is a filter', $spec->type, $filter->name)
                : self::unknown($name, $index, $fuzzy);
        }

        return $field->fuzzy ? null : sprintf('"%s" is not fuzzy: %s needs fuzzy: true (it reads z_%s)', $field->name, $spec->type, $field->name);
    }

    private static function dateProblem(string $name, ?FieldDefinition $field, ?FilterDefinition $filter, IndexDefinition $index): ?string
    {
        if ($filter === null) {
            return $field !== null ? sprintf('date reads a date filter, "%s" is a text field', $field->name) : self::unknown($name, $index, array_map(static fn(FilterDefinition $f): string => $f->name, array_values(array_filter($index->filters, static fn(FilterDefinition $f): bool => $f->type === FilterType::Date))));
        }

        return $filter->type === FilterType::Date ? null : sprintf('date needs a date filter, "%s" is a %s', $filter->name, $filter->type->value);
    }

    /** @param list<string> $known */
    private static function unknown(string $name, IndexDefinition $index, array $known): string
    {
        return sprintf('"%s" is not a field or filter of index "%s"%s; usable: %s', $name, $index->name, ProfileDefinition::hint($name, $known), implode(', ', $known));
    }
}
