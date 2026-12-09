<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Evaluate\Sweep;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;
use Fuzzphony\RecordLinkage\Scoring\Model;

/**
 * @internal (experimental) Refits m and u from human labels, blended with the active (EM) model as pseudo-counts: with few labels the result
 * stays near EM, with many it follows the reviewers. The labels are a biased sample (pairs near the thresholds), hence the strong prior
 * pull by default. Lambda and the frequent-value multipliers are kept. Pure: no database.
 */
final class Refit
{
    public const int PRIOR_WEIGHT = 50;
    public const int MIN_PER_CLASS = 30;
    public const float HOLDOUT = 0.3;

    /**
     * @param array<string, list<string>> $levelNames field => level names (stored code = index)
     * @param list<Label>                 $labels     usable labels only (the pattern fits the comparators)
     */
    public static function fit(Model $base, array $levelNames, array $labels, int $priorWeight = self::PRIOR_WEIGHT): Model
    {
        $count = ['same' => [], 'different' => []];
        $total = ['same' => [], 'different' => []];
        foreach ($labels as $label) {
            $class = $label->same ? 'same' : 'different';
            $i = 0;
            foreach ($levelNames as $field => $names) {
                $level = $names[$label->levels[$i++] ?? -1] ?? null;
                if ($level === null || $level === Comparison::MISSING || !isset($base->params[$field][$level])) {
                    continue;
                }
                $count[$class][$field][$level] = ($count[$class][$field][$level] ?? 0) + 1;
                $total[$class][$field] = ($total[$class][$field] ?? 0) + 1;
            }
        }
        $params = [];
        foreach ($base->params as $field => $levels) {
            foreach ($levels as $level => [$m, $u]) {
                $params[$field][$level] = [
                    self::blend($count['same'][$field][$level] ?? 0, $total['same'][$field] ?? 0, $m, $priorWeight),
                    self::blend($count['different'][$field][$level] ?? 0, $total['different'][$field] ?? 0, $u, $priorWeight),
                ];
            }
        }

        return new Model($base->lambda, $params, $base->freq);
    }

    /**
     * The labels split by a stable hash of their id: [training, held out].
     *
     * @param list<Label> $labels
     *
     * @return array{list<Label>, list<Label>}
     */
    public static function split(array $labels, float $holdout = self::HOLDOUT): array
    {
        $train = $held = [];
        foreach ($labels as $label) {
            (crc32('al' . $label->id) % 1000) / 1000 < $holdout ? $held[] = $label : $train[] = $label;
        }

        return [$train, $held];
    }

    /**
     * How a model does on labels: count, log-loss (natural log, probabilities clamped to 1e-6) and precision/recall/F1 at the thresholds.
     *
     * @param array<string, list<string>> $levelNames
     * @param list<Label>                 $labels
     *
     * @return array{n: int, log_loss: float|null, match: array<string, mixed>, review: array<string, mixed>}
     */
    public static function evaluate(Model $model, array $levelNames, array $labels, MatchThresholds $at): array
    {
        $sweep = new Sweep([$at->review, $at->match]);
        $loss = 0.0;
        $n = 0;
        foreach ($labels as $label) {
            $p = Posterior::probability($model, $levelNames, $label->levels);
            if ($p === null) {
                continue;
            }
            $sweep->add($p, $label->same);
            $p = min(1.0 - 1e-6, max(1e-6, $p));
            $loss -= log($label->same ? $p : 1.0 - $p);
            ++$n;
        }

        return ['n' => $n, 'log_loss' => $n === 0 ? null : round($loss / $n, 6), 'match' => $sweep->at($at->match)->toArray(), 'review' => $sweep->at($at->review)->toArray()];
    }

    private static function blend(int $n, int $of, float $prior, int $weight): float
    {
        return min(1.0, max(Model::MIN, ($n + $weight * $prior) / ($of + $weight)));
    }
}
