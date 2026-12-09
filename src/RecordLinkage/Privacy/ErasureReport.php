<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

/**
 * @experimental Public, but without a BC promise until declared stable. What one LinkQuery::forget() did (or, with a dry run, would do):
 * rows per table, counts only. It never names the key: the caller knows it, and a log of reports must not become a list of erased people.
 */
final readonly class ErasureReport implements \JsonSerializable
{
    /** @internal Built by the engine, not by application code (its parameters may change in a minor release). */
    public function __construct(
        /** erasure or objection */
        public string $reason,
        /** The key was put on the block list now (false: it was listed already). */
        public bool $listed,
        /** Anything changed (listed now, or rows deleted or redacted); false = the forget was a no-op (idempotent). */
        public bool $changed,
        public int $pairs,
        public int $review,
        public int $decisions,
        /** Cluster membership rows (0 or 1). */
        public int $members,
        /** Audit rows whose keys were redacted (the rows and the chain stay). */
        public int $auditRedacted,
        /** New clusters the remaining members split into (0 = the cluster stayed whole). */
        public int $clustersSplit,
        /** The cluster had fewer than two rows left and is gone. */
        public bool $clusterDissolved,
        public bool $dryRun = false,
    ) {}

    /** @return array{reason: string, listed: bool, changed: bool, pairs: int, review: int, decisions: int, members: int, audit_redacted: int, clusters_split: int, cluster_dissolved: bool, dry_run: bool} */
    public function toArray(): array
    {
        return [
            'reason' => $this->reason, 'listed' => $this->listed, 'changed' => $this->changed, 'pairs' => $this->pairs, 'review' => $this->review,
            'decisions' => $this->decisions, 'members' => $this->members, 'audit_redacted' => $this->auditRedacted,
            'clusters_split' => $this->clustersSplit, 'cluster_dissolved' => $this->clusterDissolved, 'dry_run' => $this->dryRun,
        ];
    }

    /** @return array{reason: string, listed: bool, changed: bool, pairs: int, review: int, decisions: int, members: int, audit_redacted: int, clusters_split: int, cluster_dissolved: bool, dry_run: bool} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
