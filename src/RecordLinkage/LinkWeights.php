<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage;

/**
 * @experimental Public, but without a BC promise until declared stable. The active trained weights of a profile, as numbers to show: the version,
 * when and on how many rows it was trained, lambda (the prior share of true matches among candidates), the prior in bits, what the
 * training reported, and per compared field and level the m, u and weight (log2 m/u). Linker::weights() makes it.
 */
final readonly class LinkWeights
{
    /**
     * @param array<string, string>                                                  $fallbacks fields whose sanity check replaced the trained values => the reason
     * @param array<string, array<string, array{m: float, u: float, weight: float}>> $levels    field => level => m, u, weight
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public int $version,
        public string $trainedAt,
        public int $rows,
        public float $lambda,
        public float $prior,
        public int $iterations,
        public bool $converged,
        public array $fallbacks,
        public array $levels,
    ) {}
}
