<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Store\PgArray;

/** @internal Each new cluster takes the id of the old cluster it shares the most members with; writes __cluster_ids and the stats ids_kept, ids_changed, ids_new, ids_retired. */
final readonly class ClusterIdCarryOver
{
    public function __construct(private RunContext $x) {}

    /**
     * Each new cluster takes the id of the old cluster it shares the most members with (ties: the older id, then the new cluster's order),
     * each old id at most once; the others get a new id from the sequence. An old id not taken is `merged` into the new cluster holding most
     * of its members, else `gone`. Writes __cluster_ids and the stats ids_kept, ids_new, ids_retired.
     */
    public function apply(Connection $c): void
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
}
