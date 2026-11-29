<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\Comparison;

/**
 * @internal Fellegi-Sunter under conditional independence: W = log2(lambda / (1 - lambda)) + sum of the field weights,
 * P = 2^W / (1 + 2^W). A missing field adds 0 (no evidence), which is also exactly how a hidden field behaves.
 */
final class Scorer
{
    /** The most explained comparisons kept before the memo starts over. */
    private const int MEMO = 20000;

    private readonly float $prior;
    /** @var list<string> */
    private readonly array $fields;
    /** @var array<string, FieldComparison> field, level, term, similarity, note => the explanation (Model::explain() is pure) */
    private array $explained = [];

    public function __construct(private readonly Model $model)
    {
        $this->prior = $model->priorWeight();
        $this->fields = array_map(strval(...), array_keys($model->params));
    }

    /**
     * @param array<string, Comparison> $comparisons field => comparison; a model field absent here counts as missing
     */
    public function score(array $comparisons): Score
    {
        foreach ($comparisons as $field => $comparison) {
            if (!isset($this->model->params[$field])) {
                throw new InvalidDefinition('linkage model', [sprintf('no parameters for field "%s"', $field)]);
            }
        }
        $weight = $this->prior;
        $fields = [];
        foreach ($this->fields as $field) {
            $explained = $this->explain($field, $comparisons[$field] ?? Comparison::missing());
            $weight += $explained->weight;
            $fields[] = $explained;
        }

        return new Score($weight, self::probability($weight), $fields);
    }

    /**
     * The composite similarity, 0..1: the evidence of the fields (the total weight without the prior) as a share of the most evidence the
     * probe could have given, i.e. the sum of the best level's weight of every probed field; a field the probe lacks adds nothing to either
     * side. Negative evidence is 0, a probe with no usable field is 0. Monotone in the evidence for a given probe.
     *
     * @param list<string> $probed the model fields the probe has a value for
     */
    public function similarity(Score $score, array $probed): float
    {
        $best = 0.0;
        foreach ($probed as $field) {
            $weights = array_map(static fn(array $mu): float => log($mu[0] / $mu[1], 2), $this->model->params[$field] ?? []);
            $best += max(0.0, $weights === [] ? 0.0 : max($weights));
        }
        if ($best <= 0.0) {
            return 0.0;
        }

        return min(1.0, max(0.0, ($score->weight - $this->prior) / $best));
    }

    /** P from the total weight in bits, stable for large |W|. */
    private function explain(string $field, Comparison $c): FieldComparison
    {
        // the similarity by its exact bits: two floats that print alike are two keys
        $key = $field . "\0" . $c->level . "\0" . ($c->term ?? "\1") . "\0" . ($c->similarity === null ? "\1" : pack('d', $c->similarity)) . "\0" . ($c->note ?? "\1");
        if (isset($this->explained[$key])) {
            return $this->explained[$key];
        }
        if (count($this->explained) >= self::MEMO) {
            $this->explained = [];
        }

        return $this->explained[$key] = $this->model->explain($field, $c);
    }

    public static function probability(float $weight): float
    {
        return $weight >= 0.0 ? 1.0 / (1.0 + 2.0 ** -$weight) : 2.0 ** $weight / (1.0 + 2.0 ** $weight);
    }
}
