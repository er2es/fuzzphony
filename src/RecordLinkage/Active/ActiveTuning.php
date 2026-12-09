<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Training\TrainingResult;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

/**
 * @internal (experimental) The glue of fuzzphony:linkage:refit and :advise: the active weights of the profile and tenant, the comparator
 * levels, which labels still fit them, and the two analyses on top. It stores at most an INACTIVE candidate version; it never activates one.
 */
final readonly class ActiveTuning
{
    public function __construct(
        private WeightsStore $store,
        private ProfileRegistry $profiles,
    ) {}

    /**
     * @param list<Label> $labels all decisions of the tenant
     *
     * @throws LinkageNotTrained no active weights
     */
    public function advise(string $profile, string $tenantKey, array $labels, float $targetPrecision = 0.99, float $targetRecall = 0.95, int $minPerClass = Refit::MIN_PER_CLASS): Advice
    {
        [$active, $names, $thresholds] = $this->context($profile, $tenantKey);
        [$usable, $stale] = $this->usable($labels, $names, $active, $profile, $tenantKey);

        return Advisor::advise($active['weights']->model, $names, $usable, $stale, $thresholds, $targetPrecision, $targetRecall, $minPerClass);
    }

    /**
     * Refits the active model from the decisions and stores the result as an inactive candidate when the guards pass.
     *
     * @param list<Label> $labels all decisions of the tenant
     *
     * @return array<string, mixed> the report; `stored` is the new version number or null, `reason` says why not
     *
     * @throws LinkageNotTrained no active weights
     */
    public function refit(string $profile, string $tenantKey, array $labels, int $priorWeight = Refit::PRIOR_WEIGHT, int $minPerClass = Refit::MIN_PER_CLASS, float $holdout = Refit::HOLDOUT, bool $dryRun = false): array
    {
        [$active, $names, $thresholds] = $this->context($profile, $tenantKey);
        [$usable, $stale] = $this->usable($labels, $names, $active, $profile, $tenantKey);
        $same = count(array_filter($usable, static fn(Label $l): bool => $l->same));
        $different = count($usable) - $same;
        $report = ['profile' => $profile, 'base_version' => $active['version'], 'labels' => ['same' => $same, 'different' => $different, 'stale' => $stale], 'prior_weight' => $priorWeight, 'holdout' => null, 'stored' => null, 'reason' => null];
        if ($same < $minPerClass || $different < $minPerClass) {
            $report['reason'] = sprintf('too few labels: %d same and %d different usable, at least %d of each are needed (label more with fuzzphony:linkage:next-labels)', $same, $different, $minPerClass);

            return $report;
        }
        $base = $active['weights']->model;
        [$train, $held] = Refit::split($usable, $holdout);
        $trialModel = Refit::fit($base, $names, $train, $priorWeight);
        $now = Refit::evaluate($base, $names, $held, $thresholds);
        $then = Refit::evaluate($trialModel, $names, $held, $thresholds);
        $report['holdout'] = ['n' => $now['n'], 'active' => $now, 'candidate' => $then];
        if ($now['n'] === 0 || $now['log_loss'] === null || $then['log_loss'] === null) {
            $report['reason'] = 'no held-out labels to check the candidate against (raise --holdout)';

            return $report;
        }
        if ($then['log_loss'] > $now['log_loss']) {
            $report['reason'] = sprintf('the candidate is worse than the active weights on the held-out labels (log-loss %.4f against %.4f): not stored', $then['log_loss'], $now['log_loss']);

            return $report;
        }
        if ($dryRun) {
            $report['reason'] = 'dry run: the candidate passes the held-out check, nothing stored';

            return $report;
        }
        $model = Refit::fit($base, $names, $usable, $priorWeight);
        $report['stored'] = $this->store->save(new TrainingResult($profile, $active['index_name'], $tenantKey, $model, $active['weights']->hashes, $active['rows_at_train'], $active['seed'], [
            'rows' => $active['rows_at_train'], 'sample' => 0, 'random_pairs' => 0, 'union_pairs' => 0, 'passes' => [], 'lambda_iterations' => 0, 'converged' => true, 'fallbacks' => [], 'capped' => [], 'frequent_values' => array_map(count(...), $model->freq), 'warnings' => [],
            ...(isset($active['stats']['gazetteer']) ? ['gazetteer' => $active['stats']['gazetteer']] : []),
            'active_learning' => ['origin' => 'decisions', 'base_version' => $active['version'], 'labels' => $report['labels'], 'prior_weight' => $priorWeight, 'holdout' => ['n' => $now['n'], 'log_loss_active' => $now['log_loss'], 'log_loss_candidate' => $then['log_loss']]],
        ]), false);

        return $report;
    }

    /**
     * @return array{array{version: int, weights: Weights, index_name: string, rows_at_train: int, seed: int, stats: array<int|string, mixed>}, array<string, list<string>>, \Fuzzphony\RecordLinkage\Scoring\MatchThresholds}
     */
    private function context(string $profile, string $tenantKey): array
    {
        $definition = $this->profiles->get($profile);
        foreach ($this->store->versions($profile, $tenantKey) as $stored) {
            if ($stored['active']) {
                $comparators = ComparatorFactory::build($definition, PackLoader::load($definition->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths()));

                return [$stored, array_map(static fn($c): array => $c->levels(), $comparators), $definition->thresholds];
            }
        }

        throw LinkageNotTrained::forProfile($profile, $tenantKey !== '');
    }

    /**
     * The labels whose pattern fits the comparators and, when their weights version is still stored, was made under the active comparator
     * hashes; the rest is stale (counted, never used).
     *
     * @param list<Label>                 $labels
     * @param array<string, list<string>> $names
     * @param array{version: int, weights: Weights, index_name: string, rows_at_train: int, seed: int, stats: array<int|string, mixed>} $active
     *
     * @return array{list<Label>, int}
     */
    private function usable(array $labels, array $names, array $active, string $name, string $tenantKey): array
    {
        $weights = $active['weights'];
        $hashes = [];
        foreach ($this->store->versions($name, $tenantKey) as $stored) {
            $hashes[$stored['version']] = $stored['weights']->hashes;
        }
        $usable = [];
        $stale = 0;
        foreach ($labels as $label) {
            $fits = count($label->levels) === count($names);
            foreach (array_keys($names) as $i => $field) {
                $fits = $fits && isset($names[$field][$label->levels[$i] ?? -1]);
            }
            if ($fits && ($label->weightsVersion === null || !isset($hashes[$label->weightsVersion]) || $hashes[$label->weightsVersion] === $weights->hashes)) {
                $usable[] = $label;
            } else {
                ++$stale;
            }
        }

        return [$usable, $stale];
    }
}
