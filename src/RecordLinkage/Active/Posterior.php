<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\Scorer;

/**
 * @internal (experimental) The match probability of a stored level pattern under a model: prior bits plus the bits of each field's level (a
 * missing field adds nothing). An approximation of a live score: no frequent-value multiplier, no profile rule.
 */
final class Posterior
{
    /**
     * @param array<string, list<string>> $levelNames field => level names, comparator order (the index is the stored code)
     * @param list<int>                   $codes
     *
     * @return float|null null when the pattern does not fit the comparators or the model
     */
    public static function probability(Model $model, array $levelNames, array $codes): ?float
    {
        if (count($codes) !== count($levelNames)) {
            return null;
        }
        $bits = $model->priorWeight();
        $i = 0;
        foreach ($levelNames as $field => $names) {
            $level = $names[$codes[$i++]] ?? null;
            if ($level === null) {
                return null;
            }
            if ($level === Comparison::MISSING) {
                continue;
            }
            if (!isset($model->params[$field][$level])) {
                return null;
            }
            [$m, $u] = $model->params[$field][$level];
            $bits += log(max($m, Model::MIN) / max($u, Model::MIN), 2);
        }

        return Scorer::probability($bits);
    }
}
