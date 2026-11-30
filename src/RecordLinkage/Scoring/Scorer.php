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
     * The composite similarity, 0..1: the evidence of the comparable fields as a share of the evidence of the perfect candidate for this
     * probe over the same fields, that is the probe scored against itself ($self: the exact level of every probed field, with the same
     * frequent-value adjustments). Comparable = a value on both sides: a field missing on the probe or on the candidate counts on neither
     * side (missing data is no disagreement; see compared() for the coverage). Negative evidence is 0, nothing comparable is 0, an
     * identical record is exactly 1. Monotone in the comparable evidence for a given probe and candidate set of fields.
     */
    public function similarity(Score $score, Score $self): float
    {
        $best = 0.0;
        $evidence = 0.0;
        foreach ($self->fields as $i => $field) {
            if ($field->level === Comparison::MISSING || $score->fields[$i]->level === Comparison::MISSING) {
                continue;
            }
            $best += $field->weight;
            $evidence += $score->fields[$i]->weight;
        }
        if ($best <= 0.0) {
            return 0.0;
        }

        return min(1.0, max(0.0, $evidence / $best));
    }

    /** How many fields were compared: a value on the probe (the $self rating) and on the candidate. */
    public function compared(Score $score, Score $self): int
    {
        $n = 0;
        foreach ($self->fields as $i => $field) {
            if ($field->level !== Comparison::MISSING && $score->fields[$i]->level !== Comparison::MISSING) {
                ++$n;
            }
        }

        return $n;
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
