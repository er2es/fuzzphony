<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;

/** @internal (experimental) Opt-in batch deduplication of a profile: the chaining guard's cluster size cap and veto probability. */
final readonly class Dedupe
{
    public function __construct(
        public int $maxClusterSize = 50,
        public float $veto = 0.01,
    ) {
        $problems = [];
        if ($maxClusterSize < 2) {
            $problems[] = 'dedupe: max_cluster_size must be at least 2';
        }
        if (!($veto > 0.0 && $veto < 1.0)) {
            $problems[] = 'dedupe: veto must be between 0 and 1 (exclusive)';
        }
        if ($problems !== []) {
            throw new InvalidDefinition('linkage profile', $problems);
        }
    }
}
