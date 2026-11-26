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
    public function __construct(private readonly Model $model)
    {
    }

    /**
     * @param array<string, Comparison> $comparisons field => comparison; a model field absent here counts as missing
     */
    public function score(array $comparisons): Score
    {
        $unknown = array_diff(array_keys($comparisons), array_keys($this->model->params));
        if ($unknown !== []) {
            throw new InvalidDefinition('linkage model', [sprintf('no parameters for field "%s"', (string) reset($unknown))]);
        }
        $weight = $this->model->priorWeight();
        $fields = [];
        foreach (array_keys($this->model->params) as $field) {
            $explained = $this->model->explain($field, $comparisons[$field] ?? Comparison::missing());
            $weight += $explained->weight;
            $fields[] = $explained;
        }

        return new Score($weight, self::probability($weight), $fields);
    }

    /** P from the total weight in bits, stable for large |W|. */
    public static function probability(float $weight): float
    {
        return $weight >= 0.0 ? 1.0 / (1.0 + 2.0 ** -$weight) : 2.0 ** $weight / (1.0 + 2.0 ** $weight);
    }
}
