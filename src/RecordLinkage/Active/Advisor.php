<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

use Fuzzphony\RecordLinkage\Evaluate\Confusion;
use Fuzzphony\RecordLinkage\Evaluate\Evaluator;
use Fuzzphony\RecordLinkage\Evaluate\Sweep;
use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;
use Fuzzphony\RecordLinkage\Scoring\Model;

/**
 * @internal (experimental) Recommends match and review thresholds from the human decisions: probabilities are recomputed from each
 * decision's levels with the ACTIVE model, swept, and the recommendation is the lowest match threshold whose measured precision reaches the target on at least MIN_ABOVE pairs (the Wilson 95 %
 * interval is reported, and a thin one is called out), and the highest review threshold that keeps the target recall of the labelled "same" pairs. Pure; the labels are
 * a biased sample (pairs near the thresholds), so recall is relative to the labelled pairs, and too few labels give numbers but no advice.
 */
final class Advisor
{
    public const int MIN_ABOVE = 20;

    /**
     * @param array<string, list<string>> $levelNames
     * @param list<Label>                 $labels      usable labels
     * @param int                         $unusable    labels left out (other comparators, undecodable)
     */
    public static function advise(Model $model, array $levelNames, array $labels, int $unusable, MatchThresholds $current, float $targetPrecision = 0.99, float $targetRecall = 0.95, int $minPerClass = Refit::MIN_PER_CLASS): Advice
    {
        $thresholds = array_values(array_unique([...Evaluator::DEFAULT_THRESHOLDS, $current->match, $current->review]));
        $sweep = new Sweep($thresholds);
        $used = 0;
        foreach ($labels as $label) {
            $p = Posterior::probability($model, $levelNames, $label->levels);
            if ($p === null) {
                ++$unusable;
                continue;
            }
            $sweep->add($p, $label->same);
            ++$used;
        }
        $same = $sweep->totalSame();
        $different = $sweep->totalDifferent();
        $enough = $same >= $minPerClass && $different >= $minPerClass;
        $notes = ['The decisions are a biased sample (pairs near the thresholds): recall is relative to the labelled pairs, not to all pairs.', 'Probabilities are recomputed from the decisions\' levels with the active weights (no frequent-value multiplier, no profile rule).'];
        $rows = array_map(static fn(Confusion $c): array => self::row($c), $sweep->rows());
        $recommended = ['match' => null, 'review' => null];
        if (!$enough) {
            $notes[] = sprintf('Not enough labels for advice: %d same and %d different, at least %d of each are needed. Label more with fuzzphony:linkage:next-labels.', $same, $different, $minPerClass);
        } else {
            foreach ($sweep->rows() as $c) {
                if ($recommended['match'] === null && $c->tp + $c->fp >= self::MIN_ABOVE && ($c->precision() ?? 0.0) >= $targetPrecision) {
                    $recommended['match'] = $c->threshold;
                    [$lower] = Wilson::interval($c->tp, $c->tp + $c->fp);
                    if ($lower < $targetPrecision) {
                        $notes[] = sprintf('The match threshold %s has a measured precision of %.4f on %d labelled pairs, but its 95%% interval reaches down to %.4f: the evidence is thin, label more pairs near it.', $c->threshold, $c->precision(), $c->tp + $c->fp, $lower);
                    }
                }
            }
            $match = $recommended['match'];
            foreach ($sweep->rows() as $c) {
                if (($c->recall() ?? 0.0) >= $targetRecall && ($match === null || $c->threshold <= $match)) {
                    $recommended['review'] = $c->threshold;
                }
            }
            if ($match === null) {
                $notes[] = sprintf('No threshold reaches a precision of %.2f with at least %d labelled pairs above it: no match threshold is recommended (label more pairs near the top, or accept a lower precision target).', $targetPrecision, self::MIN_ABOVE);
            }
            if ($recommended['review'] === null) {
                $notes[] = sprintf('No threshold keeps %.0f%% of the labelled same pairs: no review threshold is recommended.', $targetRecall * 100);
            }
        }

        return new Advice(
            ['same' => $same, 'different' => $different, 'used' => $used, 'unusable' => $unusable],
            $enough,
            ['match' => $current->match, 'review' => $current->review],
            ['match' => self::row($sweep->at($current->match)), 'review' => self::row($sweep->at($current->review))],
            $recommended,
            $rows,
            $notes,
            $targetPrecision,
            $targetRecall,
        );
    }

    /** @return array<string, mixed> */
    private static function row(Confusion $c): array
    {
        [$low, $high] = Wilson::interval($c->tp, $c->tp + $c->fp);

        return $c->toArray() + ['precision_ci95' => $c->tp + $c->fp === 0 ? null : [round($low, 4), round($high, 4)]];
    }
}
