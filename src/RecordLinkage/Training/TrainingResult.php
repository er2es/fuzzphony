<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Training;

use Fuzzphony\RecordLinkage\Scoring\Model;

/** @internal (experimental) A trained model with what it was trained on and how the training went (stored with the version). */
final readonly class TrainingResult
{
    /**
     * @param array<string, string> $hashes field => comparator hash (Weights::hashes())
     * @param array{rows: int, sample: int, random_pairs: int, union_pairs: int, passes: array<string, array{pairs: int, lambda: float, iterations: int, converged: bool, free: list<string>}>, lambda_iterations: int, converged: bool, fallbacks: array<string, string>, capped: array<string, list<string>>, frequent_values: array<string, int>, warnings: list<string>, trigger?: string, active_learning?: array<string, mixed>} $stats sample sizes, per pass pairs/iterations/convergence, sanity fallbacks, capped levels and warnings (a lambda above TrainOptions::$lambdaWarning); trigger = "auto" on a run of the worker's retraining job; active_learning = the origin of a candidate refitted from decisions (fuzzphony:linkage:refit)
     */
    public function __construct(
        public string $profile,
        public string $index,
        public string $tenantKey,
        public Model $model,
        public array $hashes,
        public int $rows,
        public int $seed,
        public array $stats,
    ) {}

    /** No sanity fallback, every EM converged. */
    public function healthy(): bool
    {
        return $this->stats['fallbacks'] === [] && $this->stats['converged'] === true;
    }
}
