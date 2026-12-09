<?php

declare(strict_types=1);

namespace App\Service;

use App\Linkage\Tables;
use Doctrine\DBAL\Connection as Dbal;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Review\Decision;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Review and Quality tabs: the review queue (`LinkQuery::reviewQueue()`), the decision button (`LinkQuery::decide()`, only with
 * DEMO_ALLOW_DECIDE=1) and `LinkQuery::evaluate()` on labelled pairs built from the truth.
 */
final readonly class ReviewDesk
{
    public const int REVIEW = 20;
    public const int PAIRS = 2000;

    public function __construct(
        private Linker $linker,
        private Dbal $dbal,
        #[Autowire(service: 'app.linkage_cache')] private CacheItemPoolInterface $cache,
        private Tables $tables,
        private DemoRecords $records,
        #[Autowire('%env(demoflag:DEMO_ALLOW_DECIDE)%')] private bool $decideAllowed = false,
    ) {}

    public function decideAllowed(): bool
    {
        return $this->decideAllowed;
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
        $rows = $this->records->records($profile, array_values(array_unique($keys)));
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
        $review = $this->tables->find($profile, 'review');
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
        $item = $this->cache->getItem(sprintf('quality2_%s_%d_%d', $profile, $runId, $this->records->rows($profile)));
        if ($item->isHit()) {
            /** @var array{sweep: list<array{threshold: float, precision: float|null, recall: float|null, f1: float|null}>, best: float|null, counts: array<string, mixed>, ms: float, weights: int, pairs: array{same: int, different: int}} */
            return $item->get();
        }
        $t = Linkage::PROFILES[$profile]['table'];
        $share = $profile === 'person' ? 'birth_date' : 'city';
        $n = self::PAIRS;
        $same = $this->dbal->fetchAllAssociative("SELECT a.id AS a, b.id AS b FROM {$t} a JOIN {$t} b ON a.entity_id = b.entity_id AND a.id < b.id ORDER BY md5(a.id::text || ':' || b.id::text) LIMIT {$n}");
        $hard = $this->dbal->fetchAllAssociative("SELECT a.id AS a, b.id AS b FROM (SELECT id, entity_id, {$share} FROM {$t} WHERE {$share} IS NOT NULL ORDER BY md5(id::text) LIMIT " . ($n * 2) . ") a JOIN {$t} b ON a.{$share} = b.{$share} AND a.entity_id <> b.entity_id AND a.id <> b.id ORDER BY md5(a.id::text || ':' || b.id::text) LIMIT " . intdiv($n, 2)); // a sample of one side before the join: every company pair of a city is millions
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
}
