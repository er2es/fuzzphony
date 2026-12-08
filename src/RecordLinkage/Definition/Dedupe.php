<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;

/**
 * @internal (experimental) Opt-in batch deduplication of a profile: the chaining guard (cluster size cap, veto probability), the largest
 * block the pair phase expands, and what a stored decision does after one of its rows changed (`keep`: applied anyway, the doctor lists it;
 * `suspend`: not applied while a fingerprint differs, the pair returns to the review queue with its previous decision), whether a decision
 * may carry a note (`notes`; the default is `suspend` for a profile with `incremental`, `keep` otherwise) and whether the decision audit log is hash-chained (`audit_chain`, tamper evidence).
 */
final readonly class Dedupe
{
    /** The default veto, tuned on the generator (tools/linkage/README.md, dedupe bench): a scored cross pair below the default review
     * threshold stops a merge; 0.01 left chains of look-alikes (person pairwise precision 88.9 % vs 95.8 %, recall 99.53 vs 99.45 %). */
    public const float VETO = 0.5;
    public const string KEEP = 'keep';
    public const string SUSPEND = 'suspend';
    public const int WORKER_TIMEOUT = 21600;
    public const array KEYS = ['max_cluster_size', 'veto', 'block_cap', 'on_change', 'notes', 'audit_chain', 'workers', 'worker_timeout', 'incremental', 'golden'];

    public function __construct(
        public int $maxClusterSize = 50,
        public float $veto = self::VETO,
        public int $blockCap = 500,
        public string $onChange = self::KEEP,
        public bool $notes = true,
        public bool $auditChain = true,
        /** the score phase's child processes when the console command runs the dedupe (1 = in the one process); the PHP API ignores it */
        public int $workers = 1,
        /** opt-in incremental linkage (the worker keeps clusters current between batch runs); null = off */
        public ?Incremental $incremental = null,
        /** opt-in golden record (survivorship rules, manual overrides; computed at read time); null = off */
        public ?Golden $golden = null,
        /** seconds a score child may run before the parent stops all of them and fails the run (0 = no limit) */
        public int $workerTimeout = self::WORKER_TIMEOUT,
    ) {
        $problems = [];
        if ($maxClusterSize < 2) {
            $problems[] = 'dedupe: max_cluster_size must be at least 2';
        }
        if (!($veto > 0.0 && $veto < 1.0)) {
            $problems[] = 'dedupe: veto must be between 0 and 1 (exclusive)';
        }
        if ($blockCap < 2) {
            $problems[] = 'dedupe: block_cap must be at least 2';
        }
        if ($workers < 1 || $workers > 64) {
            $problems[] = 'dedupe: workers must be between 1 and 64';
        }
        if ($workerTimeout < 0) {
            $problems[] = 'dedupe: worker_timeout must be 0 (no limit) or a number of seconds';
        }
        if (!in_array($onChange, [self::KEEP, self::SUSPEND], true)) {
            $problems[] = sprintf('dedupe: on_change must be "%s" or "%s"', self::KEEP, self::SUSPEND);
        }
        if ($problems !== []) {
            throw new InvalidDefinition('linkage profile', $problems);
        }
    }
}
