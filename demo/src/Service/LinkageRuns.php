<?php

declare(strict_types=1);

namespace App\Service;

use App\Linkage\Tables;
use Doctrine\DBAL\Connection as Dbal;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Clusters tab's data: the last batch dedupe run of a profile (its stats, from the run table) and its clusters measured against the
 * generator's truth column `entity_id` (a demo-only read of the demo's own tables with plain SELECTs: no index and no library call ever sees it).
 * The numbers are cached per run id (a new run is a new key).
 */
final readonly class LinkageRuns
{
    private const array BUCKETS = ['1' => [1, 1], '2' => [2, 2], '3' => [3, 3], '4' => [4, 4], '5' => [5, 5], '6-10' => [6, 10], '11-50' => [11, 50], '51+' => [51, \PHP_INT_MAX]];

    public const int PAGE = 15;

    public function __construct(
        private Dbal $dbal,
        #[Autowire(service: 'app.linkage_cache')] private CacheItemPoolInterface $cache,
        private Tables $tables,
    ) {}

    /** @return array{id: int, status: string, started: string, finished: string|null, stats: array<string, mixed>}|null the last finished run, or null when there is none */
    public function lastRun(string $profile): ?array
    {
        $runs = $this->tables->find($profile, 'runs');
        if ($runs === null) {
            return null;
        }
        $row = $this->dbal->fetchAssociative(sprintf("SELECT run_id, status, started_at::text AS started, finished_at::text AS finished, stats::text AS stats FROM %s WHERE tenant = '' AND status = 'done' AND kind = 'batch' ORDER BY run_id DESC LIMIT 1", $runs));
        if ($row === false) {
            return null;
        }
        try {
            $stats = json_decode((string) $row['stats'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $stats = null;
        }

        return ['id' => (int) $row['run_id'], 'status' => (string) $row['status'], 'started' => (string) $row['started'], 'finished' => $row['finished'] === null ? null : (string) $row['finished'], 'stats' => is_array($stats) ? $stats : []];
    }

    /**
     * The clusters of a run against the truth, computed once per run id: the two size histograms, pairwise and B-cubed precision / recall, and
     * every cluster of two or more rows with its flags (guard cut, wrong merge = more than one entity, split entity = an entity with rows
     * elsewhere).
     *
     * @return array{histogram: array<string, array{predicted: int, truth: int, predicted_pct?: float, truth_pct?: float}>, metrics: array<string, float>, rows: int, clusters: list<array{id: int, size: int, entities: int, guard: bool, wrong: bool, split: bool, label: string}>}|null
     */
    public function analysis(string $profile, int $runId): ?array
    {
        $item = $this->cache->getItem(sprintf('dedupe4_%s_%d', $profile, $runId));
        if ($item->isHit()) {
            /** @var array{histogram: array<string, array{predicted: int, truth: int, predicted_pct?: float, truth_pct?: float}>, metrics: array<string, float>, rows: int, clusters: list<array{id: int, size: int, entities: int, guard: bool, wrong: bool, split: bool, label: string}>} */
            return $item->get();
        }
        $clusters = $this->tables->find($profile, 'clusters');
        if ($clusters === null) {
            return null;
        }
        $t = Linkage::PROFILES[$profile]['table'];
        $with = <<<SQL
            WITH j AS (SELECT p.id, p.entity_id AS eid, coalesce(c.cluster_id, -p.id) AS cid, coalesce(c.guard_cut, false) AS gc
                       FROM {$t} p LEFT JOIN {$clusters} c ON c.id = p.id AND c.tenant = ''),
                 ce AS (SELECT cid, eid, count(*) AS n FROM j GROUP BY cid, eid),
                 cs AS (SELECT cid, sum(n) AS s, count(*) AS ents FROM ce GROUP BY cid),
                 es AS (SELECT eid, sum(n) AS s FROM ce GROUP BY eid)
            SQL;
        $m = $this->dbal->fetchAssociative($with . <<<'SQL'
             SELECT (SELECT sum(n * (n - 1) / 2) FROM ce) AS tp, (SELECT sum(s * (s - 1) / 2) FROM cs) AS pp, (SELECT sum(s * (s - 1) / 2) FROM es) AS tt,
                    (SELECT sum(ce.n::float8 * ce.n / cs.s) FROM ce JOIN cs USING (cid)) AS bp,
                    (SELECT sum(ce.n::float8 * ce.n / es.s) FROM ce JOIN es USING (eid)) AS br, (SELECT count(*) FROM j) AS total
            SQL) ?: [];
        $total = max(1, (int) ($m['total'] ?? 0));
        $tp = (float) ($m['tp'] ?? 0);
        $pp = (float) ($m['pp'] ?? 0);
        $tt = (float) ($m['tt'] ?? 0);
        $p = $pp > 0 ? $tp / $pp : 1.0;
        $r = $tt > 0 ? $tp / $tt : 1.0;
        $bp = (float) ($m['bp'] ?? 0) / $total;
        $br = (float) ($m['br'] ?? 0) / $total;
        $metrics = [
            'pair_precision' => $p, 'pair_recall' => $r, 'pair_f1' => $p + $r > 0 ? 2 * $p * $r / ($p + $r) : 0.0,
            'b3_precision' => $bp, 'b3_recall' => $br, 'b3_f1' => $bp + $br > 0 ? 2 * $bp * $br / ($bp + $br) : 0.0,
        ];

        $histogram = array_map(static fn(): array => ['predicted' => 0, 'truth' => 0], self::BUCKETS);
        foreach (['predicted' => 'SELECT s, count(*) AS c FROM cs GROUP BY s', 'truth' => 'SELECT s, count(*) AS c FROM es GROUP BY s'] as $side => $sql) {
            foreach ($this->dbal->fetchAllAssociative($with . ' ' . $sql) as $row) {
                foreach (self::BUCKETS as $label => [$from, $to]) {
                    if ((int) $row['s'] >= $from && (int) $row['s'] <= $to) {
                        $histogram[$label][$side] += (int) $row['c'];
                    }
                }
            }
        }

        $top = 1;
        foreach ($histogram as $h) {
            $top = max($top, $h['predicted'], $h['truth']);
        }
        foreach ($histogram as $label => $h) { // bar widths on a log scale
            $histogram[$label]['predicted_pct'] = round(log(1 + $h['predicted']) / log(1 + $top) * 100, 1);
            $histogram[$label]['truth_pct'] = round(log(1 + $h['truth']) / log(1 + $top) * 100, 1);
        }

        $list = [];
        foreach ($this->dbal->fetchAllAssociative($with . <<<SQL
             , cg AS (SELECT cid, bool_or(gc) AS gc, min(id) AS first FROM j GROUP BY cid),
               sp AS (SELECT ce.cid, bool_or(ce.n < es.s) AS split FROM ce JOIN es USING (eid) GROUP BY ce.cid)
             SELECT cs.cid, cs.s, cs.ents, cg.gc, sp.split, p.name
             FROM cs JOIN cg USING (cid) JOIN sp USING (cid) JOIN {$t} p ON p.id = cg.first
             WHERE cs.s > 1 ORDER BY cs.s DESC, cs.cid LIMIT 50000
             SQL) as $row) {
            $list[] = ['id' => (int) $row['cid'], 'size' => (int) $row['s'], 'entities' => (int) $row['ents'], 'guard' => (bool) $row['gc'], 'wrong' => (int) $row['ents'] > 1, 'split' => (bool) $row['split'], 'label' => (string) $row['name']];
        }
        $out = ['histogram' => $histogram, 'metrics' => $metrics, 'rows' => $total, 'clusters' => $list];
        $item->set($out);
        $item->expiresAfter(604800);
        $this->cache->save($item);

        return $out;
    }

    /**
     * The members of one cluster with the truth column.
     *
     * @return list<array<string, mixed>>
     */
    public function members(string $profile, int $cluster): array
    {
        $clusters = $this->tables->find($profile, 'clusters');
        if ($clusters === null) {
            return [];
        }
        $columns = implode(', ', array_map(static fn(string $f): string => $f === 'birth_date' ? 'p.birth_date::text AS birth_date' : 'p.' . $f, Linkage::fields($profile)));

        return $this->dbal->fetchAllAssociative(sprintf("SELECT p.id, p.locale, p.entity_id, %s FROM %s p JOIN %s c ON c.id = p.id AND c.tenant = '' WHERE c.cluster_id = :c ORDER BY p.id LIMIT 60", $columns, Linkage::PROFILES[$profile]['table'], $clusters), ['c' => $cluster]);
    }
}
