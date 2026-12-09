<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\Rule;

/**
 * @internal The profile's rules (Definition\Rule) applied to a scored pair, after the Fellegi-Sunter sum: first every firing rule's bits
 * (in the profile's order), then the floors (hard evidence lifts the weight just over the verdict's cut-off), then the caps (a veto lowers it
 * just under its cut-off; a veto wins over hard evidence). Every rule that changed the weight is a line of the explanation named
 * `rule:<name>`, level `bonus` / `penalty` / `floor` / `cap`, weight = its change in bits, so the lines still add up to the total.
 * It reads the comparisons the lookup made: a field the viewer may not see is never compared, it is missing here as well.
 */
final readonly class RuleSet
{
    /** How far past a cut-off a floor / cap puts the weight, in bits (P then sits clearly on the right side of it). */
    public const float MARGIN = 0.01;

    /**
     * @param array<string, Rule>   $rules name => rule
     * @param array<string, string> $types compared field => comparator kind
     */
    public function __construct(
        private array $rules = [],
        private array $types = [],
        private MatchThresholds $thresholds = new MatchThresholds(),
    ) {}

    public static function of(ProfileDefinition $profile, MatchThresholds $thresholds): self
    {
        return new self($profile->rules, array_map(static fn(Comparator $c): string => $c->type, $profile->compare), $thresholds);
    }

    public function isEmpty(): bool
    {
        return $this->rules === [];
    }

    /** @param array<string, Comparison> $comparisons field => comparison (a field absent here is missing) */
    public function apply(Score $score, array $comparisons): Score
    {
        if ($this->rules === []) {
            return $score;
        }
        $weight = $score->weight;
        $lines = [];
        $floors = [];
        $caps = [];
        foreach ($this->rules as $name => $rule) {
            if (!$this->fires($rule, $comparisons)) {
                continue;
            }
            if ($rule->bits !== 0.0) {
                $weight += $rule->bits;
                $lines[] = new FieldComparison('rule:' . $name, $rule->bits > 0 ? 'bonus' : 'penalty', $rule->bits, 1.0, 1.0);
            }
            if ($rule->floor !== null) {
                $floors[$name] = $rule->floor;
            }
            if ($rule->cap !== null) {
                $caps[$name] = $rule->cap;
            }
        }
        foreach ($floors as $name => $floor) {
            $least = self::logit($floor === 'match' ? $this->thresholds->match : $this->thresholds->review) + self::MARGIN;
            if ($weight < $least) {
                $lines[] = new FieldComparison('rule:' . $name, 'floor', $least - $weight, 1.0, 1.0, null, $floor);
                $weight = $least;
            }
        }
        foreach ($caps as $name => $cap) {
            $most = self::logit($cap === 'review' ? $this->thresholds->match : $this->thresholds->review) - self::MARGIN;
            if ($weight > $most) {
                $lines[] = new FieldComparison('rule:' . $name, 'cap', $most - $weight, 1.0, 1.0, null, $cap);
                $weight = $most;
            }
        }

        return $lines === [] ? $score : new Score($weight, Scorer::probability($weight), [...$score->fields, ...$lines]);
    }

    /** @param array<string, Comparison> $comparisons */
    private function fires(Rule $rule, array $comparisons): bool
    {
        foreach ($rule->all as $field => $outcomes) {
            if (!$this->holds($field, $outcomes, $comparisons)) {
                return false;
            }
        }
        foreach ($rule->none as $field => $outcomes) {
            if ($this->holds($field, $outcomes, $comparisons)) {
                return false;
            }
        }
        if ($rule->any === []) {
            return true;
        }
        $n = 0;
        foreach ($rule->any as $field => $outcomes) {
            $n += $this->holds($field, $outcomes, $comparisons) ? 1 : 0;
        }

        return $n >= $rule->anyMin;
    }

    /**
     * @param list<string>              $outcomes
     * @param array<string, Comparison> $comparisons
     */
    private function holds(string $field, array $outcomes, array $comparisons): bool
    {
        return Rule::holds($this->types[$field] ?? '', $comparisons[$field] ?? Comparison::missing(), $outcomes);
    }

    /** The weight in bits at which P = $p. */
    private static function logit(float $p): float
    {
        return log($p / (1.0 - $p), 2);
    }
}
