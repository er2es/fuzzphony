<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\CompanyNameComparator;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Compare\DateComparator;
use Fuzzphony\RecordLinkage\Compare\ExactComparator;
use Fuzzphony\RecordLinkage\Compare\IdentifierComparator;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Compare\StringComparator;

/**
 * @experimental Public, but without a BC promise until declared stable. A scoring rule of a profile: an explicit, bounded adjustment applied AFTER the Fellegi-Sunter sum, for the
 * evidence the sum cannot see because it treats the fields as independent (a birth date, a mother and a place that agree together are
 * one family, not three coincidences; two different valid identifiers are two entities whatever the names say).
 *
 * The rule fires when every clause of `$all` holds, at least `$anyMin` clauses of `$any` hold (when it has any) and no clause of `$none`
 * holds. A clause is a compared field and the outcomes it accepts (any of them): a level of the field's comparator, a note of it, `agree`
 * (the levels that say "the same": AGREE), `disagree` (any other level that is not missing), `missing`, `present`, or for a date
 * `years_apart>N` (both years known, more than N apart, not a one-digit slip). A hidden field is missing, so a rule reads only what the viewer
 * may see. The effects: `$bits` added to the weight (a bonus > 0, a penalty < 0, |bits| <= MAX_BITS), a `$floor` (the verdict is at least
 * review / match: hard evidence) or a `$cap` (at most review / non_match: a veto). Each firing is a line of the explanation, in bits.
 * The training does not read the rules: the weights stay the conditional-independence estimates, the rules correct the total.
 */
final readonly class Rule
{
    public const float MAX_BITS = 30.0;
    public const array FLOORS = ['review', 'match'];
    public const array CAPS = ['non_match', 'review'];
    public const array KEYS = ['all', 'any', 'any_min', 'none', 'bits', 'floor', 'cap'];

    /** Per comparator kind, the levels `agree` stands for: the strong agreements (a shared family name alone, a same region are not). */
    public const array AGREE = [
        Comparator::PERSON_NAME => ['exact', 'same_tokens', 'nickname', 'via_birth_name', 'family_given_close', 'close'],
        Comparator::COMPANY_NAME => ['core_same_form', 'core_form_differs', 'token_set', 'close'],
        Comparator::DATE => ['exact', 'swapped', 'one_off'],
        Comparator::PLACE => ['exact', 'close'],
        Comparator::STRING => ['exact', 'close'],
        Comparator::EXACT => ['exact'],
        Comparator::IDENTIFIER => ['exact_valid', 'exact_invalid', 'one_edit'],
    ];

    /** Per comparator kind, the notes a clause may name. */
    public const array NOTES = [
        Comparator::PERSON_NAME => ['other_order', 'nickname', 'married_name', 'given_initial', 'birth_name'],
        Comparator::COMPANY_NAME => ['legal_form_differs'],
        Comparator::DATE => ['swapped_day_month', 'one_component_off', 'unparsable'],
        Comparator::PLACE => [],
        Comparator::STRING => [],
        Comparator::EXACT => [],
        Comparator::IDENTIFIER => ['checksum_invalid', 'typo', 'same_core', 'both_valid'],
    ];

    /**
     * @param array<string, list<string>> $all   field => accepted outcomes; every clause must hold
     * @param array<string, list<string>> $any   at least $anyMin of these must hold (none given = no such condition)
     * @param array<string, list<string>> $none  no clause may hold
     * @param string|null                 $floor review | match
     * @param string|null                 $cap   non_match | review
     */
    public function __construct(
        public array $all = [],
        public array $any = [],
        public int $anyMin = 1,
        public array $none = [],
        public float $bits = 0.0,
        public ?string $floor = null,
        public ?string $cap = null,
    ) {
        $problems = [];
        if ($all === [] && $any === []) {
            $problems[] = 'a rule needs an "all" or an "any" condition (a rule on "none" alone would fire on every pair)';
        }
        if ($any !== [] && ($anyMin < 1 || $anyMin > count($any))) {
            $problems[] = sprintf('any_min must be between 1 and the number of "any" clauses (%d)', count($any));
        }
        if (!is_finite($bits) || abs($bits) > self::MAX_BITS) {
            $problems[] = sprintf('bits must be a number between -%1$s and %1$s', self::MAX_BITS);
        }
        if ($floor !== null && !in_array($floor, self::FLOORS, true)) {
            $problems[] = sprintf('floor must be one of %s', implode(', ', self::FLOORS));
        }
        if ($cap !== null && !in_array($cap, self::CAPS, true)) {
            $problems[] = sprintf('cap must be one of %s', implode(', ', self::CAPS));
        }
        if ($floor !== null && $cap !== null) {
            $problems[] = 'a rule is either hard evidence (floor) or a veto (cap), not both';
        }
        if ($bits === 0.0 && $floor === null && $cap === null) {
            $problems[] = 'a rule needs an effect: bits, floor or cap';
        }
        foreach (['all' => $all, 'any' => $any, 'none' => $none] as $part => $clauses) {
            foreach ($clauses as $field => $outcomes) {
                if ($outcomes === []) {
                    $problems[] = sprintf('%s.%s: name at least one outcome', $part, $field);
                }
            }
        }
        if ($problems !== []) {
            throw new InvalidDefinition('linkage rule', $problems);
        }
    }

    /** @return list<string> every field the rule reads */
    public function fields(): array
    {
        return array_values(array_unique(array_map(strval(...), [...array_keys($this->all), ...array_keys($this->any), ...array_keys($this->none)])));
    }

    /**
     * The problems of the rule's clauses against the profile's comparators (unknown field, an outcome the comparator never gives).
     *
     * @param array<string, Comparator> $compare
     *
     * @return list<string>
     */
    public function clauseProblems(array $compare): array
    {
        $problems = [];
        $names = array_map(strval(...), array_keys($compare));
        foreach (['all' => $this->all, 'any' => $this->any, 'none' => $this->none] as $part => $clauses) {
            foreach ($clauses as $field => $outcomes) {
                $spec = $compare[$field] ?? null;
                if ($spec === null) {
                    $problems[] = sprintf('%s: "%s" is not a compared field%s; compared: %s', $part, $field, ProfileDefinition::hint((string) $field, $names), implode(', ', $names));
                    continue;
                }
                $known = self::outcomes($spec->type);
                foreach ($outcomes as $outcome) {
                    if (!in_array($outcome, $known, true) && !($spec->type === Comparator::DATE && self::yearsApart($outcome) !== null)) {
                        $problems[] = sprintf('%s.%s: unknown outcome "%s" for %s%s; known: %s%s', $part, $field, $outcome, $spec->type, ProfileDefinition::hint($outcome, $known), implode(', ', $known), $spec->type === Comparator::DATE ? ', years_apart>N' : '');
                    }
                }
            }
        }

        return $problems;
    }

    /** @return list<string> what a clause on a comparator of this kind may name */
    public static function outcomes(string $type): array
    {
        $levels = match ($type) {
            Comparator::PERSON_NAME => PersonNameComparator::LEVELS,
            Comparator::COMPANY_NAME => CompanyNameComparator::LEVELS,
            Comparator::DATE => DateComparator::LEVELS,
            Comparator::PLACE => PlaceComparator::LEVELS,
            Comparator::STRING => StringComparator::LEVELS,
            Comparator::EXACT => ExactComparator::LEVELS,
            default => IdentifierComparator::LEVELS,
        };

        return array_values(array_unique([...$levels, ...(self::NOTES[$type] ?? []), 'agree', 'disagree', 'present']));
    }

    /**
     * Whether a comparison of a comparator of this kind is one of the outcomes.
     *
     * @internal used by the scoring (RuleSet), not part of the API
     *
     * @param list<string> $outcomes
     */
    public static function holds(string $type, Comparison $c, array $outcomes): bool
    {
        foreach ($outcomes as $outcome) {
            $holds = match ($outcome) {
                Comparison::MISSING => $c->isMissing(),
                'present' => !$c->isMissing(),
                'agree' => in_array($c->level, self::AGREE[$type] ?? [], true),
                'disagree' => !$c->isMissing() && !in_array($c->level, self::AGREE[$type] ?? [], true),
                default => $c->level === $outcome || $c->note === $outcome || (($n = self::yearsApart($outcome)) !== null && $c->distance !== null && $c->distance > $n),
            };
            if ($holds) {
                return true;
            }
        }

        return false;
    }

    /** N of a `years_apart>N` outcome, else null. */
    private static function yearsApart(string $outcome): ?int
    {
        return preg_match('/^years_apart>(\d{1,3})$/', $outcome, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * From a YAML/array entry: `{ all: { birth_date: exact, name: [family_only] }, none: { tax_id: agree }, bits: -6, cap: review }`.
     *
     * @param list<string> $problems collects what is wrong; the result is then null
     */
    public static function fromConfig(mixed $config, string $where, array &$problems): ?self
    {
        if (!is_array($config)) {
            $problems[] = sprintf('%s: must be a map with all / any / none and bits / floor / cap', $where);

            return null;
        }
        $before = count($problems);
        foreach (array_keys($config) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $problems[] = sprintf('%s: unknown key "%s"%s; known: %s', $where, $key, ProfileDefinition::hint((string) $key, self::KEYS), implode(', ', self::KEYS));
            }
        }
        $clauses = [];
        foreach (['all', 'any', 'none'] as $part) {
            $clauses[$part] = [];
            $value = $config[$part] ?? [];
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                $problems[] = sprintf('%s.%s: must be a map of field => outcome(s)', $where, $part);
                continue;
            }
            foreach ($value as $field => $outcomes) {
                $outcomes = is_string($outcomes) ? [$outcomes] : $outcomes;
                if (!is_array($outcomes) || !array_is_list($outcomes) || array_any($outcomes, static fn(mixed $o): bool => !is_string($o) || $o === '')) {
                    $problems[] = sprintf('%s.%s.%s: an outcome or a list of outcomes', $where, $part, $field);
                    continue;
                }
                /** @var list<string> $outcomes */
                $clauses[$part][(string) $field] = $outcomes;
            }
        }
        $anyMin = $config['any_min'] ?? 1;
        $bits = $config['bits'] ?? 0.0;
        $floor = $config['floor'] ?? null;
        $cap = $config['cap'] ?? null;
        if (!is_int($anyMin)) {
            $problems[] = sprintf('%s: any_min must be an integer', $where);
        }
        if (!is_int($bits) && !is_float($bits)) {
            $problems[] = sprintf('%s: bits must be a number', $where);
        }
        if (($floor !== null && !is_string($floor)) || ($cap !== null && !is_string($cap))) {
            $problems[] = sprintf('%s: floor and cap must be verdict names', $where);
        }
        if (count($problems) > $before || !is_int($anyMin) || !(is_int($bits) || is_float($bits)) || !(is_string($floor) || $floor === null) || !(is_string($cap) || $cap === null)) {
            return null;
        }
        try {
            return new self($clauses['all'], $clauses['any'], $anyMin, $clauses['none'], (float) $bits, $floor, $cap);
        } catch (InvalidDefinition $e) {
            array_push($problems, ...array_map(static fn(string $v): string => $where . ': ' . $v, $e->violations));

            return null;
        }
    }
}
