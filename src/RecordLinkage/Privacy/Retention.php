<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

use Fuzzphony\Core\Exception\InvalidConfiguration;

/**
 * @internal (experimental) How long linkage keeps what (`fuzzphony.linkage.retention`, GDPR spec 6.1). null = keep. The block list is
 * never purged (it is the erasure itself); the incremental membership log goes after membership_days (365); run rows are kept for the last DedupeRun::KEEP_RUNS runs by the run itself.
 */
final readonly class Retention
{
    public const int MAX_ROWS = 1_000_000;

    public function __construct(
        /** Audit rows older than this are deleted (the oldest first: the rest of the chain still verifies). */
        public int $auditDays = 730,
        /** A decision whose row is gone (orphan) for this long is deleted (a `purge` audit row each). */
        public ?int $orphanDecisionDays = 30,
        /** Review entries of a run that finished this long ago are deleted (the next run builds the queue again). */
        public ?int $reviewDays = 180,
        /** Decisions older than this are deleted, orphan or not (null: a human decision is kept while both rows exist). */
        public ?int $decisionDays = null,
        /** Cluster members of a run that finished this long ago are deleted (null: kept until the next run replaces them). */
        public ?int $clusterDays = null,
        /** Rows deleted per table, profile and tenant in one purge (the rest goes with the next one). */
        public int $maxRows = 10_000,
        /** Membership log steps (incremental: why a row joined, left, split or merged; they name keys) older than this are deleted (null = keep). */
        public ?int $membershipDays = 365,
    ) {
        foreach (['audit_days' => $auditDays, 'orphan_decisions_days' => $orphanDecisionDays, 'review_days' => $reviewDays, 'decisions_days' => $decisionDays, 'clusters_days' => $clusterDays, 'membership_days' => $membershipDays] as $key => $days) {
            if ($days !== null && ($days < 1 || $days > 36_500)) {
                throw new InvalidConfiguration(sprintf('fuzzphony.linkage.retention.%s must be between 1 and 36500 days, got %d.', $key, $days));
            }
        }
        if ($maxRows < 1 || $maxRows > self::MAX_ROWS) {
            throw new InvalidConfiguration(sprintf('fuzzphony.linkage.retention.max_rows must be between 1 and %d, got %d.', self::MAX_ROWS, $maxRows));
        }
    }
}
