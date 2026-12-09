<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;

/**
 * @internal The one place that turns field comparisons into a score: the trained model, then the profile's rules. Only this class builds a
 * Scorer or a RuleSet. The probe against itself is the raw model score WITHOUT the rules (the yardstick of similarity), a pair is always
 * scored with them.
 */
final readonly class ScoringPolicy
{
    private Scorer $scorer;
    private RuleSet $rules;

    /** @param MatchThresholds $ruleThresholds the thresholds the rules' caps and floors map to (a lookup: the query's, a dedupe or an evaluation: the profile's) */
    public function __construct(ProfileDefinition $profile, Model $model, MatchThresholds $ruleThresholds)
    {
        $this->scorer = new Scorer($model);
        $this->rules = RuleSet::of($profile, $ruleThresholds);
    }

    /** @param array<string, \Fuzzphony\RecordLinkage\Compare\Comparison> $selfComparisons */
    public function probe(array $selfComparisons): Score
    {
        return $this->scorer->score($selfComparisons);
    }

    /** @param array<string, \Fuzzphony\RecordLinkage\Compare\Comparison> $comparisons */
    public function pair(?Score $self, array $comparisons): ScoredPair
    {
        return new ScoredPair($this->rules->apply($this->scorer->score($comparisons), $comparisons), $self, $this->scorer);
    }
}
