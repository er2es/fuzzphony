<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Store\PgArray;

/** @internal The R phase of a dedupe run: the erasure anti-join, the re-clustering after an erased key, the carry-over of cluster ids, the audit of suspended decisions and the live swap. */
final readonly class SwapPhase
{
    public function __construct(private RunContext $x) {}

    public function run(): void
    {
        if ($this->x->options->dryRun) {
            $this->x->connection->transactional(function (Connection $c): void {
                $this->x->clearRun($c, $this->x->run);
                $c->execute(sprintf("UPDATE %s SET status = 'dry_run', finished_at = now(), cursor = '{}', stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r", $this->x->t('runs')), ['s' => RunContext::encode($this->x->stats), 't' => $this->x->tenantKey, 'r' => $this->x->run]);
            });
            $this->x->dropRuntime($this->x->run);
            $this->x->cursor = ['phase' => 'done'];

            return;
        }
        $next = $this->x->t('clusters_next');
        $live = $this->x->t('clusters');
        $this->x->connection->transactional(function (Connection $c) use ($next, $live): void {
            $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => DedupeRun::mutationLock($this->x->names, $this->x->profile->name, $this->x->tenantKey)]);
            $c->execute('SET LOCAL statement_timeout = 0');
            // keys on the block list are never taken in, whenever they were listed (an erasure committed after the key phase read the list,
            // a long transaction, an import): ONE anti-join of the run's output against the current list, no time gate (GDPR review H1)
            $erased = fn(string $column): string => sprintf('EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s)', $this->x->t('erased'), Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:f AS text)', 'CAST(' . $column . ' AS text)'));
            $ek = ['e' => $this->x->tenantKey, 'f' => $this->x->tenantKey] + $this->x->erasureParams;
            $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND (%s OR %s)', $this->x->t('review_next'), $erased('n.a'), $erased('n.b')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND (%s OR %s)', $this->x->t('pairs'), $erased('n.a'), $erased('n.b')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            if ($this->x->dedupe->incremental !== null) {
                $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND %s', $this->x->t('rows_next'), $erased('n.id')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            }
            $gone = $c->fetchAll(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND %s RETURNING n.local', $next, $erased('n.id')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            if ($gone !== []) {
                // the clusters that held an erased key are merged again without it (a link through the erased person must not survive: H2)
                $this->recluster($c, array_values(array_unique(array_map(static fn(array $r): int => Coerce::int($r['local']), $gone))));
            }

            new ClusterIdCarryOver($this->x)->apply($c);
            // a pair decided after this run read the decisions is not open any more (a suspended pair stays, unless decided again since)
            $c->execute(
                sprintf('DELETE FROM %1$s n USING %2$s d WHERE n.tenant = :t AND n.run_id = :r AND d.tenant = n.tenant AND d.a = n.a AND d.b = n.b AND (n.previous IS NULL OR d.decided_at >= (SELECT started_at FROM %3$s WHERE tenant = :u AND run_id = :s))', $this->x->t('review_next'), $this->x->t('decisions'), $this->x->t('runs')),
                ['t' => $this->x->tenantKey, 'r' => $this->x->run, 'u' => $this->x->tenantKey, 's' => $this->x->run],
            );
            $this->auditSuspended($c);
            $this->refreshStats($c, $next);

            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t', $live), ['t' => $this->x->tenantKey]);
            $c->execute(
                sprintf('INSERT INTO %s (tenant, id, cluster_id, run_id, guard_cut, fp, fp_version) SELECT n.tenant, n.id, n.cluster_id, n.run_id, n.guard_cut, f.fp, %d FROM %s n LEFT JOIN LATERAL (%s) f ON true WHERE n.tenant = :t AND n.run_id = :r', $live, Fingerprint::VERSION, $next, $this->x->fingerprintOf('n.id', 'f')),
                ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $this->x->fingerprintParams('f'),
            );
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t', $this->x->t('review')), ['t' => $this->x->tenantKey]);
            $c->execute(
                sprintf('INSERT INTO %s (tenant, a, b, run_id, probability, levels, weights_version, guard_cut, previous) SELECT tenant, a, b, run_id, probability, levels, weights_version, guard_cut, previous FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('review'), $this->x->t('review_next')),
                ['t' => $this->x->tenantKey, 'r' => $this->x->run],
            );
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $next), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('review_next')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            if ($this->x->dedupe->incremental !== null) {
                $this->swapLedger($c);
            }
            $c->execute(sprintf("UPDATE %s SET status = 'done', finished_at = now(), cursor = '{}', stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r", $this->x->t('runs')), ['s' => RunContext::encode($this->x->stats), 't' => $this->x->tenantKey, 'r' => $this->x->run]);
        });
        // after the commit: the runtime tables, the pairs of older runs and old run rows go (readers never needed them)
        $this->x->dropRuntime($this->x->run);
        $this->x->connection->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id <> :r', $this->x->t('pairs')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
        $this->x->connection->execute(
            sprintf("DELETE FROM %1\$s WHERE tenant = :t AND status NOT IN ('running', 'failed') AND run_id NOT IN (SELECT run_id FROM %1\$s WHERE tenant = :u ORDER BY run_id DESC LIMIT %2\$d)", $this->x->t('runs'), DedupeRun::KEEP_RUNS),
            ['t' => $this->x->tenantKey, 'u' => $this->x->tenantKey],
        );
        $this->x->cursor = ['phase' => 'done'];
    }

    /**
     * Incremental linkage (opt-in): the rows the run saw (their fingerprints as the key phase read them) become the ledger, and the tenant's watermark is
     * reset to the run's own (start minus the overlap): every change since the run read the sidecar is replayed on top of this snapshot (idempotent).
     * A reindex during the run leaves reindexed_seen behind, so the next cycle compares every row.
     */
    private function swapLedger(Connection $c): void
    {
        $t = ['t' => $this->x->tenantKey, 'r' => $this->x->run];
        // a dirty mark (fp NULL: a decision or an unforget that landed while the run read its snapshot) survives the swap
        $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND fp IS NOT NULL', $this->x->t('rows')), ['t' => $this->x->tenantKey]);
        $c->execute(sprintf('INSERT INTO %s (tenant, id, fp, fp_version, seen_at) SELECT tenant, id, fp, %d, now() FROM %s WHERE tenant = :t AND run_id = :r ON CONFLICT (tenant, id) DO NOTHING', $this->x->t('rows'), Fingerprint::VERSION, $this->x->t('rows_next')), $t);
        $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('rows_next')), $t);
        $c->execute(
            sprintf('INSERT INTO %1$s (tenant, watermark, parked, backlog, deletes_at) SELECT :t, watermark, NULL, 0, NULL FROM %2$s WHERE tenant = :u AND run_id = :r ON CONFLICT (tenant) DO UPDATE SET watermark = EXCLUDED.watermark, parked = NULL, backlog = 0, deletes_at = NULL', $this->x->t('state'), $this->x->t('runs')),
            $t + ['u' => $this->x->tenantKey],
        );
        $c->execute(
            sprintf('UPDATE %1$s s SET reindexed_seen = m.reindexed_at FROM %2$s m, %3$s r WHERE s.tenant = :t AND m.index_name = :i AND r.tenant = :u AND r.run_id = :r AND m.reindexed_at <= r.started_at', $this->x->t('state'), $this->x->names->meta(), $this->x->t('runs')),
            $t + ['u' => $this->x->tenantKey, 'i' => $this->x->index->name],
        );
    }
    /**
     * The run's numbers again from what the swap puts live: the erasure filter and the re-clustering at the swap (and a pair decided since)
     * changed clusters, edges and the open queue after the cluster phase counted them (GDPR review LOW).
     */
    private function refreshStats(Connection $c, string $next): void
    {
        $t = ['t' => $this->x->tenantKey, 'r' => $this->x->run];
        $histogram = [];
        $rows = 0;
        foreach ($c->fetchAll(sprintf('SELECT size, count(*) AS n FROM (SELECT count(*) AS size FROM %s WHERE tenant = :t AND run_id = :r GROUP BY local) q GROUP BY size ORDER BY size', $next), $t) as $row) {
            $size = Coerce::int($row['size']);
            $histogram[(string) $size] = Coerce::int($row['n']);
            $rows += $size * Coerce::int($row['n']);
        }
        $this->x->stats['clusters'] = array_sum($histogram);
        $this->x->stats['clustered_rows'] = $rows;
        $this->x->stats['largest_cluster'] = $histogram === [] ? 0 : max(array_map(intval(...), array_keys($histogram)));
        $this->x->stats['histogram'] = $histogram;
        $this->x->stats['edges'] = Coerce::int($c->fetchValue(sprintf("SELECT count(*) FROM %s WHERE tenant = :t AND run_id = :r AND verdict = 'm'", $this->x->t('pairs')), $t));
        $this->x->stats['review'] = Coerce::int($c->fetchValue(sprintf('SELECT count(*) FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('review_next')), $t));
    }

    /**
     * The given clusters of the run's output once more through ConstrainedMerge, over their members left after the erasure filter, the
     * run's stored edges and vetoes between them and the decisions that apply: the largest part keeps the local number, the other parts
     * get new ones, a row left alone leaves (as Erasure::recluster() does for a forget outside a run).
     *
     * @param list<int> $locals
     */
    private function recluster(Connection $c, array $locals): void
    {
        $next = $this->x->t('clusters_next');
        $t = ['t' => $this->x->tenantKey, 'r' => $this->x->run];
        $fresh = Coerce::int($c->fetchValue(sprintf('SELECT coalesce(max(local), 0) + 1 FROM %s WHERE tenant = :t AND run_id = :r', $next), $t));
        [$applied] = new DecisionReader($this->x)->read();
        foreach ($locals as $local) {
            $members = array_map(static fn(array $r): string => Coerce::str($r['k']), $c->fetchAll(sprintf('SELECT CAST(id AS text) AS k FROM %s WHERE tenant = :t AND run_id = :r AND local = :l ORDER BY id', $next), $t + ['l' => $local]));
            $in = array_flip($members);
            $edges = $vetoes = [];
            foreach ($c->fetchAll(sprintf("SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v FROM %s WHERE tenant = :t AND run_id = :r AND verdict IN ('m', 'v') AND a = ANY(CAST(:ma AS %s[])) AND b = ANY(CAST(:mb AS %s[])) ORDER BY a, b", $this->x->t('pairs'), $this->x->type, $this->x->type), $t + ['ma' => PgArray::of($members), 'mb' => PgArray::of($members)]) as $row) {
                $pair = [Coerce::str($row['a']), Coerce::str($row['b']), Coerce::float($row['p'])];
                if ($row['v'] === 'm') {
                    $edges[] = $pair;
                } else {
                    // a run's clusters never hold a veto inside (the merge cuts it); only a stale pair could
                    $vetoes[] = $pair; // @codeCoverageIgnore
                }
            }
            $decided = array_values(array_filter($applied, static fn(array $d): bool => isset($in[$d[0]], $in[$d[1]])));
            $result = ConstrainedMerge::run($members, $edges, $vetoes, $decided, $this->x->dedupe->maxClusterSize);
            $plan = ReclusterPlan::of($members, $result);
            $parts = $plan->parts;
            if ($plan->alone !== []) {
                $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:g AS %s[]))', $next, $this->x->type), $t + ['g' => PgArray::of($plan->alone)]);
            }
            foreach (array_slice($parts, 1) as $part) {
                $c->execute(sprintf('UPDATE %s SET local = :n WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:p AS %s[]))', $next, $this->x->type), $t + ['n' => $fresh++, 'p' => PgArray::of($part)]);
            }
            if ($plan->cut !== []) {
                // a cluster of the run is at most max_cluster_size: only an erased bridge of a larger input can cut again (Erasure::recluster has the test)
                $c->execute(sprintf('UPDATE %s SET guard_cut = true WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:p AS %s[]))', $next, $this->x->type), $t + ['p' => PgArray::of($plan->cut)]); // @codeCoverageIgnore
            }
        }
    }

    /**
     * One `suspend` audit row per decision this run sends back to review (on_change: suspend) that the live queue does not hold as
     * suspended yet: a decision suspended run after run is logged once. Actor `system:dedupe`, via `command`; inside the swap transaction.
     */
    private function auditSuspended(Connection $c): void
    {
        $rows = $c->fetchAll(
            sprintf(
                'SELECT CAST(n.a AS text) AS a, CAST(n.b AS text) AS b, n.previous, d.decision_id FROM %1$s n LEFT JOIN %2$s d ON d.tenant = n.tenant AND d.a = n.a AND d.b = n.b
                 WHERE n.tenant = :t AND n.run_id = :r AND n.previous IS NOT NULL AND NOT EXISTS (SELECT 1 FROM %3$s l WHERE l.tenant = n.tenant AND l.a = n.a AND l.b = n.b AND l.previous IS NOT NULL) ORDER BY n.a, n.b',
                $this->x->t('review_next'),
                $this->x->t('decisions'),
                $this->x->t('review'),
            ),
            ['t' => $this->x->tenantKey, 'r' => $this->x->run],
        );
        foreach ($rows as $row) {
            AuditChain::append($c, $this->x->t('decision_log'), $this->x->dedupe->auditChain, $this->x->tenantKey, 'suspend', Coerce::str($row['a']), Coerce::str($row['b']), $this->x->type, null, Coerce::str($row['previous']), $row['decision_id'] === null ? null : Coerce::int($row['decision_id']), 'system:dedupe', 'command', false);
        }
        $this->x->stats['decisions_suspended_new'] = count($rows);
    }
}
