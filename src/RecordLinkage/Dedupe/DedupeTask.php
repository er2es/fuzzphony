<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Store\PgArray;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) One dedupe run of one profile and tenant: the phases of DedupeRun, their cursor and their stats. Built per call
 * of DedupeRun::run() (which holds the run's advisory lock).
 */
final class DedupeTask
{
    private readonly RunContext $x;

    /**
     * @param array<string, Working>    $comparators
     * @param \Closure(): Weights       $weights
     * @param (\Closure(string, int): void)|null $progress
     */
    public function __construct(
        Connection $connection,
        Names $names,
        ProfileDefinition $profile,
        Dedupe $dedupe,
        IndexDefinition $index,
        bool|int|float|string|null $tenant,
        string $tenantKey,
        LocalePack $pack,
        array $comparators,
        \Closure $weights,
        DedupeOptions $options,
        ?\Closure $progress,
        Pepper $pepper = new Pepper(),
    ) {
        $this->x = new RunContext($connection, $names, $profile, $dedupe, $index, $tenant, $tenantKey, $pack, $comparators, $weights, $options, $progress, $pepper);
    }

    public function execute(): DedupeResult
    {
        $ledger = new RunLedger($this->x);
        $ledger->open();
        try {
            foreach (['keys', 'pairs', 'score', 'cluster', 'swap'] as $phase) {
                if ($this->x->cursor['phase'] !== $phase) {
                    continue;
                }
                $started = hrtime(true);
                match ($phase) {
                    'keys' => (new KeyPhase($this->x))->run(),
                    'pairs' => (new PairPhase($this->x))->run(),
                    'score' => (new ScorePhase($this->x))->run(),
                    'cluster' => (new ClusterPhase($this->x))->run(),
                    'swap' => $this->swap(),
                };
                $seconds = is_array($this->x->stats['seconds'] ?? null) ? $this->x->stats['seconds'] : [];
                $seconds[$phase] = round(Coerce::float($seconds[$phase] ?? 0.0) + (hrtime(true) - $started) / 1e9, 3);
                $this->x->stats['seconds'] = $seconds;
                $this->x->save();
            }
        } catch (\Throwable $e) {
            $ledger->failed($e);

            throw $e;
        }

        return new DedupeResult($this->x->profile->name, $this->x->tenantKey, $this->x->run, $this->x->options->dryRun ? 'dry_run' : 'done', $this->x->stats);
    }

    // ---------------------------------------------------------------------------------------------------------------------- K keys


    // --------------------------------------------------------------------------------------------------------------------- P pairs


    // --------------------------------------------------------------------------------------------------------------------- S score



    // ------------------------------------------------------------------------------------------------------------------- C cluster



    // ---------------------------------------------------------------------------------------------------------------------- R swap

    private function swap(): void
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
            $c->fetchValue('SELECT pg_advisory_xact_lock(hashtext(:k))', ['k' => DedupeRun::mutationLock($this->x->profile->name, $this->x->tenantKey)]);
            $c->execute('SET LOCAL statement_timeout = 0');
            // keys on the block list are never taken in, whenever they were listed (an erasure committed after the key phase read the list,
            // a long transaction, an import): ONE anti-join of the run's output against the current list, no time gate (GDPR review H1)
            $erased = fn(string $column): string => sprintf('EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s)', $this->x->t('erased'), Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:f AS text)', 'CAST(' . $column . ' AS text)'));
            $ek = ['e' => $this->x->tenantKey, 'f' => $this->x->tenantKey] + $this->x->erasureParams;
            $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND (%s OR %s)', $this->x->t('review_next'), $erased('n.a'), $erased('n.b')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND (%s OR %s)', $this->x->t('pairs'), $erased('n.a'), $erased('n.b')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            $gone = $c->fetchAll(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND %s RETURNING n.local', $next, $erased('n.id')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            if ($gone !== []) {
                // the clusters that held an erased key are merged again without it (a link through the erased person must not survive: H2)
                $this->recluster($c, array_values(array_unique(array_map(static fn(array $r): int => Coerce::int($r['local']), $gone))));
            }

            $this->carryOverIds($c);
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
     * Each new cluster takes the id of the old cluster it shares the most members with (ties: the older id, then the new cluster's order),
     * each old id at most once; the others get a new id from the sequence. An old id not taken is `merged` into the new cluster holding most
     * of its members, else `gone`. Writes __cluster_ids and the stats ids_kept, ids_new, ids_retired.
     */
    private function carryOverIds(Connection $c): void
    {
        $next = $this->x->t('clusters_next');
        $overlap = $c->fetchAll(
            sprintf('SELECT n.local, o.cluster_id, count(*) AS n FROM %s n JOIN %s o ON o.tenant = n.tenant AND o.id = n.id WHERE n.tenant = :t AND n.run_id = :r GROUP BY n.local, o.cluster_id', $next, $this->x->t('clusters')),
            ['t' => $this->x->tenantKey, 'r' => $this->x->run],
        );
        $candidates = array_map(static fn(array $r): array => [Coerce::int($r['n']), Coerce::int($r['cluster_id']), Coerce::int($r['local'])], $overlap);
        usort($candidates, static fn(array $x, array $y): int => [$y[0], $x[1], $x[2]] <=> [$x[0], $y[1], $y[2]]);
        $assigned = [];
        $taken = [];
        foreach ($candidates as [, $old, $local]) {
            if (!isset($assigned[$local]) && !isset($taken[$old])) {
                $assigned[$local] = $old;
                $taken[$old] = $local;
            }
        }
        $locals = array_map(static fn(array $r): int => Coerce::int($r['local']), $c->fetchAll(sprintf('SELECT DISTINCT local FROM %s WHERE tenant = :t AND run_id = :r ORDER BY local', $next), ['t' => $this->x->tenantKey, 'r' => $this->x->run]));
        $fresh = array_values(array_filter($locals, static fn(int $l): bool => !isset($assigned[$l])));
        $ids = $fresh === [] ? [] : array_map(static fn(array $r): int => Coerce::int($r['id']), $c->fetchAll(sprintf('SELECT nextval(%s) AS id FROM generate_series(1, %d) ORDER BY 1', 'CAST(' . RunContext::quote($this->x->t('cluster_seq')) . ' AS regclass)', count($fresh))));
        $new = [];
        foreach ($fresh as $i => $local) {
            $assigned[$local] = $ids[$i];
            $new[] = $ids[$i];
        }
        foreach (array_chunk($assigned, 20000, true) as $chunk) {
            $c->execute(
                sprintf('UPDATE %s n SET cluster_id = m.id FROM unnest(CAST(:l AS int[]), CAST(:i AS bigint[])) AS m(l, id) WHERE n.tenant = :t AND n.run_id = :r AND n.local = m.l', $next),
                ['l' => PgArray::of(array_keys($chunk)), 'i' => PgArray::of(array_values($chunk)), 't' => $this->x->tenantKey, 'r' => $this->x->run],
            );
        }
        // the old ids that were not carried over: merged into the cluster holding most of their members, else gone
        $successor = [];
        foreach ($candidates as [, $old, $local]) {
            if (!isset($taken[$old]) && !isset($successor[$old])) {
                $successor[$old] = $assigned[$local];
            }
        }
        $old = array_map(static fn(array $r): int => Coerce::int($r['cluster_id']), $c->fetchAll(sprintf('SELECT DISTINCT cluster_id FROM %s WHERE tenant = :t', $this->x->t('clusters')), ['t' => $this->x->tenantKey]));
        $retired = array_values(array_filter($old, static fn(int $id): bool => !isset($taken[$id])));
        $ids = $this->x->t('cluster_ids');
        if ($new !== []) {
            $c->execute(sprintf("INSERT INTO %s (tenant, cluster_id, status) SELECT :t, x, 'active' FROM unnest(CAST(:i AS bigint[])) AS x ON CONFLICT (tenant, cluster_id) DO NOTHING", $ids), ['t' => $this->x->tenantKey, 'i' => PgArray::of($new)]);
        }
        if ($retired !== []) {
            $c->execute(
                sprintf("UPDATE %s c SET status = CASE WHEN m.s IS NULL THEN 'gone' ELSE 'merged' END, successor = m.s, changed_at = now() FROM unnest(CAST(:i AS bigint[]), CAST(:s AS bigint[])) AS m(i, s) WHERE c.tenant = :t AND c.cluster_id = m.i", $ids),
                ['i' => PgArray::of($retired), 's' => PgArray::of(array_map(static fn(int $id): ?int => $successor[$id] ?? null, $retired)), 't' => $this->x->tenantKey],
            );
        }
        // a kept id whose members changed (rows joined or left): the id is stable, its content is not
        $size = static function (array $rows): array {
            $out = [];
            foreach ($rows as $r) {
                \assert(is_array($r));
                $out[Coerce::int($r['k'])] = Coerce::int($r['n']);
            }

            return $out;
        };
        $oldSize = $size($c->fetchAll(sprintf('SELECT cluster_id AS k, count(*) AS n FROM %s WHERE tenant = :t GROUP BY cluster_id', $this->x->t('clusters')), ['t' => $this->x->tenantKey]));
        $newSize = $size($c->fetchAll(sprintf('SELECT local AS k, count(*) AS n FROM %s WHERE tenant = :t AND run_id = :r GROUP BY local', $next), ['t' => $this->x->tenantKey, 'r' => $this->x->run]));
        $shared = [];
        foreach ($overlap as $r) {
            $shared[Coerce::int($r['cluster_id']) . ':' . Coerce::int($r['local'])] = Coerce::int($r['n']);
        }
        $changed = 0;
        foreach ($taken as $old => $local) {
            $n = $shared[$old . ':' . $local] ?? 0;
            $changed += ($oldSize[$old] ?? 0) !== $n || ($newSize[$local] ?? 0) !== $n ? 1 : 0;
        }
        $this->x->stats['ids_kept'] = count($taken);
        $this->x->stats['ids_changed'] = $changed;
        $this->x->stats['ids_new'] = count($new);
        $this->x->stats['ids_retired'] = count($retired);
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
        [$applied] = (new DecisionReader($this->x))->read();
        foreach ($locals as $local) {
            $members = array_map(static fn(array $r): string => Coerce::str($r['k']), $c->fetchAll(sprintf('SELECT CAST(id AS text) AS k FROM %s WHERE tenant = :t AND run_id = :r AND local = :l ORDER BY id', $next), $t + ['l' => $local]));
            $in = array_flip($members);
            $edges = $vetoes = [];
            foreach ($c->fetchAll(sprintf("SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v FROM %s WHERE tenant = :t AND run_id = :r AND verdict IN ('m', 'v') AND a = ANY(CAST(:ma AS %s[])) AND b = ANY(CAST(:mb AS %s[])) ORDER BY a, b", $this->x->t('pairs'), $this->x->type, $this->x->type), $t + ['ma' => PgArray::of($members), 'mb' => PgArray::of($members)]) as $row) {
                $pair = [Coerce::str($row['a']), Coerce::str($row['b']), Coerce::float($row['p'])];
                if ($row['v'] === 'm') {
                    $edges[] = $pair;
                } else {
                    $vetoes[] = $pair;
                }
            }
            $decided = array_values(array_filter($applied, static fn(array $d): bool => isset($in[$d[0]], $in[$d[1]])));
            $result = ConstrainedMerge::run($members, $edges, $vetoes, $decided, $this->x->dedupe->maxClusterSize);
            $parts = $result->clusters;
            usort($parts, static fn(array $x, array $y): int => count($y) <=> count($x));
            $placed = $parts === [] ? [] : array_merge(...$parts);
            $alone = array_values(array_diff($members, $placed));
            if ($alone !== []) {
                $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:g AS %s[]))', $next, $this->x->type), $t + ['g' => PgArray::of($alone)]);
            }
            foreach (array_slice($parts, 1) as $part) {
                $c->execute(sprintf('UPDATE %s SET local = :n WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:p AS %s[]))', $next, $this->x->type), $t + ['n' => $fresh++, 'p' => PgArray::of($part)]);
            }
            $cut = [];
            foreach ($result->rejected as [$a, $b]) {
                $cut[$a] = $cut[$b] = true;
            }
            if ($cut !== []) {
                $c->execute(sprintf('UPDATE %s SET guard_cut = true WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:p AS %s[]))', $next, $this->x->type), $t + ['p' => PgArray::of(array_map(strval(...), array_keys($cut)))]);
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
