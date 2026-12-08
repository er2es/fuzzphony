<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;

/**
 * @internal (experimental) Opt-in golden record of a profile with dedupe (`dedupe.golden: true` or `{fields: {name: [manual, most_frequent]}}`):
 * the best value of every index field of a cluster, computed at read time from the members' own values by a chain of survivorship rules per field
 * (each rule narrows the candidates, the next breaks the ties). A field that is not listed uses DEFAULT_CHAIN. Nothing is stored but the manual overrides.
 */
final readonly class Golden
{
    public const string MANUAL = 'manual';
    public const string SOURCE_PRIORITY = 'source_priority';
    public const string MOST_RECENT = 'most_recent';
    public const string MOST_COMPLETE = 'most_complete';
    public const string MOST_FREQUENT = 'most_frequent';
    public const string LONGEST = 'longest';
    public const array RULES = [self::MANUAL, self::SOURCE_PRIORITY, self::MOST_RECENT, self::MOST_COMPLETE, self::MOST_FREQUENT, self::LONGEST];
    public const array DEFAULT_CHAIN = [self::MANUAL, self::MOST_FREQUENT, self::MOST_COMPLETE, self::MOST_RECENT];

    /**
     * @param array<string, list<string>>                      $fields        field => its rule chain
     * @param array<string, array{field: string, in: list<string>}> $recentFilters field => the members `most_recent` may pick from: those whose value of the
     *                                                                         other index field `field` is one of `in` (compared trimmed, ignoring case)
     */
    public function __construct(public array $fields = [], public array $recentFilters = [])
    {
        $problems = [];
        foreach ($recentFilters as $field => $filter) {
            if (!in_array(self::MOST_RECENT, $fields[$field] ?? self::DEFAULT_CHAIN, true)) {
                $problems[] = sprintf('dedupe.golden.recent_filters.%s: the rule chain of "%s" has no most_recent to filter', $field, $field);
            }
            if ($filter['field'] === '' || $filter['in'] === []) {
                $problems[] = sprintf('dedupe.golden.recent_filters.%s: needs a field and a non-empty "in" list', $field);
            }
        }
        foreach ($fields as $field => $chain) {
            if ($chain === []) {
                $problems[] = sprintf('dedupe.golden.fields.%s: the rule list must not be empty', $field);
            }
            foreach ($chain as $rule) {
                if (!in_array($rule, self::RULES, true)) {
                    $problems[] = sprintf('dedupe.golden.fields.%s: unknown rule "%s"%s; known: %s', $field, $rule, ProfileDefinition::hint($rule, self::RULES), implode(', ', self::RULES));
                }
            }
            if (count(array_unique($chain)) !== count($chain)) {
                $problems[] = sprintf('dedupe.golden.fields.%s: a rule is listed twice', $field);
            }
        }
        if ($problems !== []) {
            throw new InvalidDefinition('linkage profile', $problems);
        }
    }

    /** @return array{field: string, in: list<string>}|null */
    public function recentFilter(string $field): ?array
    {
        return $this->recentFilters[$field] ?? null;
    }

    /** @return list<string> */
    public function chain(string $field): array
    {
        return $this->fields[$field] ?? self::DEFAULT_CHAIN;
    }

    /** @param array<array-key, mixed>|bool $value */
    public static function parse(array|bool $value): ?self
    {
        if ($value === false) {
            return null;
        }
        $map = $value === true ? [] : $value;
        foreach (array_keys($map) as $key) {
            if (!in_array($key, ['fields', 'recent_filters'], true)) {
                throw new InvalidDefinition('', [sprintf('dedupe.golden: unknown key "%s"; known: fields, recent_filters', $key)]);
            }
        }
        $fields = $map['fields'] ?? [];
        if (!is_array($fields)) {
            throw new InvalidDefinition('', ['dedupe.golden: fields must be a map of field => list of rules']);
        }
        $chains = [];
        foreach ($fields as $field => $chain) {
            if (!is_array($chain) || !array_is_list($chain) || array_any($chain, static fn(mixed $r): bool => !is_string($r))) {
                throw new InvalidDefinition('', [sprintf('dedupe.golden.fields.%s: must be a list of rule names', $field)]);
            }
            $chains[(string) $field] = array_values(array_filter($chain, is_string(...)));
        }

        $filters = [];
        $raw = $map['recent_filters'] ?? [];
        if (!is_array($raw)) {
            throw new InvalidDefinition('', ['dedupe.golden: recent_filters must be a map of field => {field, in}']);
        }
        foreach ($raw as $field => $filter) {
            $where = sprintf('dedupe.golden.recent_filters.%s', $field);
            if (!is_array($filter) || array_diff(array_keys($filter), ['field', 'in']) !== [] || !is_string($filter['field'] ?? null) || !is_array($filter['in'] ?? null) || !array_is_list($filter['in']) || array_any($filter['in'], static fn(mixed $v): bool => !is_string($v))) {
                throw new InvalidDefinition('', [$where . ': must be {field: <index field>, in: [<values>]}']);
            }
            $filters[(string) $field] = ['field' => $filter['field'], 'in' => array_values(array_filter($filter['in'], is_string(...)))];
        }

        return new self($chains, $filters);
    }
}
