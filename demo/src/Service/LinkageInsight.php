<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection as Dbal;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Review\Decision;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the Clusters, Review and Quality tabs of /linkage show: the last batch dedupe run of a profile (its stats, read from the run table),
 * the clusters measured against the generator's truth column `entity_id` (a demo-only read of the demo's own tables, joined to the cluster
 * members with plain SELECTs: no index and no library call ever sees `entity_id`), the review queue (`LinkQuery::reviewQueue()`), the
 * decision button (`LinkQuery::decide()`, only with DEMO_ALLOW_DECIDE=1) and `LinkQuery::evaluate()` on labelled pairs built from the truth.
 * The numbers are cached per run id (a new run is a new key).
 */
final readonly class LinkageInsight
{
    /** Cluster-size buckets of the histograms: label => [from, to]. */
    private const array BUCKETS = ['1' => [1, 1], '2' => [2, 2], '3' => [3, 3], '4' => [4, 4], '5' => [5, 5], '6-10' => [6, 10], '11-50' => [11, 50], '51+' => [51, \PHP_INT_MAX]];

    public const int PAGE = 15;
    public const int REVIEW = 20;
    public const int PAIRS = 2000;

    public function __construct(
        private Linker $linker,
        private Dbal $dbal,
        #[Autowire(service: 'app.linkage_cache')] private CacheItemPoolInterface $cache,
        #[Autowire('%env(bool:DEMO_ALLOW_DECIDE)%')] private bool $decideAllowed = false,
    ) {}

    public function decideAllowed(): bool
    {
        return $this->decideAllowed;
    }

    /** The dedupe table of a profile (`clusters`, `runs`, ...): found in the catalog, so the demo needs no knowledge of the naming. */
    private function table(string $profile, string $object): ?string
    {
        $found = $this->dbal->fetchOne(
            "SELECT format('%I.%I', schemaname, tablename) FROM pg_tables WHERE tablename LIKE :n ORDER BY schemaname LIMIT 1",
            ['n' => '%lk\\_' . $profile . '\\_\\_' . $object],
        );

        return is_string($found) ? $found : null;
    }

    /** @return array{id: int, status: string, started: string, finished: string|null, stats: array<string, mixed>}|null the last finished run, or null when there is none */
    public function lastRun(string $profile): ?array
    {
        $runs = $this->table($profile, 'runs');
        if ($runs === null) {
            return null;
        }
        $row = $this->dbal->fetchAssociative(sprintf("SELECT run_id, status, started_at::text AS started, finished_at::text AS finished, stats::text AS stats FROM %s WHERE tenant = '' AND status = 'done' AND kind = 'batch' ORDER BY run_id DESC LIMIT 1", $runs));
        if ($row === false) {
            return null;
        }
        $stats = json_decode((string) $row['stats'], true);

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
        $clusters = $this->table($profile, 'clusters');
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
        $clusters = $this->table($profile, 'clusters');
        if ($clusters === null) {
            return [];
        }
        $columns = implode(', ', array_map(static fn(string $f): string => $f === 'birth_date' ? 'p.birth_date::text AS birth_date' : 'p.' . $f, Linkage::fields($profile)));

        return $this->dbal->fetchAllAssociative(sprintf("SELECT p.id, p.locale, p.entity_id, %s FROM %s p JOIN %s c ON c.id = p.id AND c.tenant = '' WHERE c.cluster_id = :c ORDER BY p.id LIMIT 60", $columns, Linkage::PROFILES[$profile]['table'], $clusters), ['c' => $cluster]);
    }

    /**
     * Twenty open pairs of the review queue, the most uncertain first, each with both rows and a similarity (the share of the positive
     * evidence in all the evidence of the pair's fields, so that the badge uses the band colours of the lookup results).
     *
     * @return array{total: int, pairs: list<array{a: array<string, mixed>, b: array<string, mixed>, probability: float|null, similarity: float, fields: list<array<string, mixed>>, guard: bool}>}
     */
    public function review(string $profile): array
    {
        $page = $this->linker->profile($profile)->asSystem()->unlogged()->reviewQueue(self::REVIEW);
        $keys = [];
        foreach ($page->pairs as $pair) {
            $keys[] = (int) $pair->a;
            $keys[] = (int) $pair->b;
        }
        $rows = $this->records($profile, array_values(array_unique($keys)));
        $pairs = [];
        foreach ($page->pairs as $pair) {
            $up = $down = 0.0;
            foreach ($pair->fields as $f) {
                if ($f->level === 'missing' || str_starts_with($f->name, 'rule:')) {
                    continue;
                }
                $f->weight >= 0 ? $up += $f->weight : $down -= $f->weight;
            }
            $pairs[] = [
                'a' => $rows[(int) $pair->a] ?? ['id' => $pair->a], 'b' => $rows[(int) $pair->b] ?? ['id' => $pair->b],
                'probability' => $pair->probability, 'similarity' => $up + $down > 0 ? $up / ($up + $down) : 0.0,
                'fields' => array_map(static fn($f): array => $f->toArray(), $pair->fields), 'guard' => $pair->guardCut,
            ];
        }
        $review = $this->table($profile, 'review');
        $total = $review === null ? 0 : (int) $this->dbal->fetchOne(sprintf("SELECT count(*) FROM %s WHERE tenant = ''", $review));

        return ['total' => $total, 'pairs' => $pairs];
    }

    /** Records a human decision as the demo's system actor; the pair leaves the queue at the next dedupe run or at once, as the library decides. */
    public function decide(string $profile, int $a, int $b, bool $same): void
    {
        if (!$this->decideAllowed) {
            return;
        }
        $this->linker->profile($profile)->asSystem()->unlogged()->decide($a, $b, $same ? Decision::Same : Decision::Different, 'demo review');
    }

    /**
     * `LinkQuery::evaluate()` on 2000 same and 2000 different pairs built from the truth (the different ones: half random, half sharing a
     * birth date or a city, so that they are not trivial), once per run id.
     *
     * @return array{sweep: list<array{threshold: float, precision: float|null, recall: float|null, f1: float|null}>, best: float|null, counts: array<string, mixed>, ms: float, weights: int, pairs: array{same: int, different: int}}|null
     */
    public function quality(string $profile, int $runId): ?array
    {
        $item = $this->cache->getItem(sprintf('quality2_%s_%d_%d', $profile, $runId, $this->rows($profile)));
        if ($item->isHit()) {
            /** @var array{sweep: list<array{threshold: float, precision: float|null, recall: float|null, f1: float|null}>, best: float|null, counts: array<string, mixed>, ms: float, weights: int, pairs: array{same: int, different: int}} */
            return $item->get();
        }
        $t = Linkage::PROFILES[$profile]['table'];
        $share = $profile === 'person' ? 'birth_date' : 'city';
        $n = self::PAIRS;
        $same = $this->dbal->fetchAllAssociative("SELECT a.id AS a, b.id AS b FROM {$t} a JOIN {$t} b ON a.entity_id = b.entity_id AND a.id < b.id ORDER BY md5(a.id::text || ':' || b.id::text) LIMIT {$n}");
        $hard = $this->dbal->fetchAllAssociative("SELECT a.id AS a, b.id AS b FROM {$t} a JOIN {$t} b ON a.{$share} = b.{$share} AND a.entity_id <> b.entity_id AND a.id < b.id WHERE a.{$share} IS NOT NULL ORDER BY md5(a.id::text || ':' || b.id::text) LIMIT " . intdiv($n, 2));
        $random = $this->dbal->fetchAllAssociative("SELECT x.id AS a, y.id AS b FROM (SELECT id, entity_id, row_number() OVER (ORDER BY md5(id::text || 'x')) AS r FROM {$t} LIMIT {$n}) x JOIN (SELECT id, entity_id, row_number() OVER (ORDER BY md5(id::text || 'y')) AS r FROM {$t} LIMIT {$n}) y USING (r) WHERE x.entity_id <> y.entity_id AND x.id <> y.id LIMIT " . ($n - count($hard)));
        $file = tempnam(sys_get_temp_dir(), 'lkpairs');
        if ($file === false) {
            return null;
        }
        $out = "key_a,key_b,label\n";
        foreach ($same as $p) {
            $out .= $p['a'] . ',' . $p['b'] . ",same\n";
        }
        foreach (array_merge($hard, $random) as $p) {
            $out .= $p['a'] . ',' . $p['b'] . ",different\n";
        }
        file_put_contents($file, $out);
        try {
            $report = $this->linker->profile($profile)->asSystem()->unlogged()->evaluate($file, [0.5, 0.7, 0.8, 0.9, 0.95, 0.99, 0.999]);
        } finally {
            @unlink($file);
        }
        $sweep = [];
        foreach ($report->sweep as $c) {
            $sweep[] = ['threshold' => $c->threshold, 'precision' => $c->precision(), 'recall' => $c->recall(), 'f1' => $c->f1()];
        }
        $result = ['sweep' => $sweep, 'best' => $report->bestThreshold, 'counts' => $report->counts, 'ms' => $report->tookMs, 'weights' => $report->weightsVersion, 'pairs' => ['same' => count($same), 'different' => count($hard) + count($random)]];
        $item->set($result);
        $item->expiresAfter(604800);
        $this->cache->save($item);

        return $result;
    }

    private function rows(string $profile): int
    {
        return (int) $this->dbal->fetchOne('SELECT count(*) FROM ' . Linkage::PROFILES[$profile]['table']);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function records(string $profile, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $columns = implode(', ', array_map(static fn(string $f): string => $f === 'birth_date' ? 'birth_date::text AS birth_date' : $f, Linkage::fields($profile)));
        $rows = [];
        foreach ($this->dbal->fetchAllAssociative(sprintf('SELECT id, locale, entity_id, %s FROM %s WHERE id IN (%s)', $columns, Linkage::PROFILES[$profile]['table'], implode(', ', $ids))) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $rows;
    }
}
