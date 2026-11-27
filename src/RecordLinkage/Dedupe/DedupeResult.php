<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

/**
 * @internal (experimental) What a dedupe run of one profile and tenant did: its run id, its final status (done, dry_run) and the stats
 * stored with the run (counts per phase, the cluster size histogram, guard cuts, decisions, cluster ids kept and issued, seconds per phase).
 * Counts and keys of rows only: no field value.
 *
 * @phpstan-type Stats array<string, mixed>
 */
final readonly class DedupeResult
{
    /** @param array<string, mixed> $stats */
    public function __construct(
        public string $profile,
        public string $tenantKey,
        public int $runId,
        public string $status,
        public array $stats,
    ) {}
}
