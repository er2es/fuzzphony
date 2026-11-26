<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\Comparator;
use Fuzzphony\RecordLinkage\Compare\Comparison;

/**
 * @internal The Fellegi-Sunter parameters of a profile: the prior lambda (P a blocked candidate is a true match) and, per compared
 * field and level, m = P(level | same entity) and u = P(level | different entities). Estimates below MIN are clamped so no weight is infinite.
 *
 * Term frequencies (`$freq`, field => term => ratio): an agreement on a frequent value (a comparison carrying a term found here) uses
 * u x ratio instead of the level's average u, where ratio = f(value) / sum of f^2 over the field's values; for an exact agreement this is
 * u = f(value), the probability that a random record has that value. Only values seen at least FREQ_FLOOR times in the training sample
 * are stored, so no individual's value is.
 */
final readonly class Model
{
    public const float MIN = 1e-6;

    /**
     * @param array<string, array<string, array{float, float}>> $params field => level => [m, u], the `missing` level excluded
     * @param array<string, array<string, float>>                $freq   field => frequency term => u multiplier (> 0)
     */
    public function __construct(
        public float $lambda,
        public array $params,
        public array $freq = [],
    ) {
        $problems = [];
        if (!($lambda > 0.0 && $lambda < 1.0)) {
            $problems[] = 'lambda must be between 0 and 1 (exclusive)';
        }
        foreach ($params as $field => $levels) {
            if ($levels === []) {
                $problems[] = sprintf('field "%s" has no levels', $field);
            }
            foreach ($levels as $level => [$m, $u]) {
                if (!($m > 0.0 && $m <= 1.0 && $u > 0.0 && $u <= 1.0)) {
                    $problems[] = sprintf('field "%s" level "%s": m and u must be in (0, 1]', $field, $level);
                }
            }
        }
        foreach ($freq as $field => $terms) {
            foreach ($terms as $term => $ratio) {
                if (!($ratio > 0.0) || !is_finite($ratio)) {
                    $problems[] = sprintf('field "%s" term "%s": the frequency ratio must be a positive number', $field, $term);
                }
            }
        }
        if ($problems !== []) {
            throw new InvalidDefinition('linkage model', $problems);
        }
    }

    /**
     * The shipped priors of the comparators as a model (start values for training; also the scoring defaults in tests).
     *
     * @param array<string, Comparator> $comparators field => comparator
     */
    public static function fromPriors(array $comparators, float $lambda = 0.05): self
    {
        return new self($lambda, array_map(static fn(Comparator $c): array => $c->priors(), $comparators));
    }

    public function priorWeight(): float
    {
        return log($this->lambda / (1.0 - $this->lambda), 2);
    }

    public function explain(string $field, Comparison $comparison): FieldComparison
    {
        if ($comparison->isMissing()) {
            return new FieldComparison($field, Comparison::MISSING, 0.0, 1.0, 1.0, $comparison->similarity, $comparison->note);
        }
        if (!isset($this->params[$field][$comparison->level])) {
            throw new InvalidDefinition('linkage model', [sprintf('field "%s" has no level "%s"', $field, $comparison->level)]);
        }
        [$m, $u] = $this->params[$field][$comparison->level];
        if ($comparison->term !== null && isset($this->freq[$field][$comparison->term])) {
            $u = min(1.0, $u * $this->freq[$field][$comparison->term]);
        }
        $m = max($m, self::MIN);
        $u = max($u, self::MIN);

        return new FieldComparison($field, $comparison->level, log($m / $u, 2), $m, $u, $comparison->similarity, $comparison->note);
    }
}
