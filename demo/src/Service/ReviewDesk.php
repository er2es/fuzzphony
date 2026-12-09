<?php

declare(strict_types=1);

namespace App\Service;

use App\Linkage\Tables;
use Doctrine\DBAL\Connection as Dbal;
use Fuzzphony\RecordLinkage\Active\ActiveTuning;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\RecordLinkage\Review\BulkCriteria;
use Fuzzphony\RecordLinkage\Review\Decision;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidQuery;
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
    /** The most pairs one bulk decision of the demo covers (the library's own ceiling is higher), and the default. */
    public const int BULK_CAP = 1000;
    public const int BULK_DEFAULT = 100;
    public const int BULK_SHOWN = 10;

    public function __construct(
        private Linker $linker,
        private Dbal $dbal,
        #[Autowire(service: 'app.linkage_cache')] private CacheItemPoolInterface $cache,
        private Tables $tables,
        private DemoRecords $records,
        #[Autowire(service: 'fuzzphony.linkage.store')] private WeightsStore $store,
        private ProfileRegistry $profiles,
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

    /** How many pairs the Active learning panel offers (the library allows 1 to 50). */
    public const int NEXT_LABELS = 8;

    /**
     * The Active learning panel: the pairs most worth a human label (`LinkQuery::nextLabels()`, with both rows), the decisions counted as
     * labels (`LinkQuery::labels()`) and the read-only threshold advice computed from them (the logic of `fuzzphony:linkage:advise`).
     * Nothing here changes a weight or a threshold.
     *
     * @return array{next: list<array<string, mixed>>, labels: array{same: int, different: int}, advice: \Fuzzphony\RecordLinkage\Active\Advice|null, error: string}
     */
    public function activeLearning(string $profile): array
    {
        $query = $this->linker->profile($profile)->asSystem()->unlogged();
        $labels = $query->labels();
        $same = count(array_filter($labels, static fn($l): bool => $l->same));
        $next = $query->nextLabels(self::NEXT_LABELS);
        $keys = [];
        foreach ($next as $n) {
            $keys[] = (int) $n->a;
            $keys[] = (int) $n->b;
        }
        $rows = $this->records->records($profile, array_values(array_unique($keys)));
        $pairs = [];
        foreach ($next as $n) {
            $pairs[] = [
                'a' => $rows[(int) $n->a] ?? ['id' => $n->a], 'b' => $rows[(int) $n->b] ?? ['id' => $n->b],
                'probability' => $n->probability, 'reason' => $n->reason, 'fields' => array_map(static fn($f): array => $f->toArray(), $n->fields),
            ];
        }
        $advice = null;
        $error = '';
        try {
            $advice = (new ActiveTuning($this->store, $this->profiles))->advise($profile, '', $labels);
        } catch (FuzzphonyException $e) {
            $error = $e->getMessage();
        }

        return ['next' => $pairs, 'labels' => ['same' => $same, 'different' => count($labels) - $same], 'advice' => $advice, 'error' => $error];
    }

    /**
     * The refit as a dry run only (`fuzzphony:linkage:refit --dry-run`): the held-out check of a candidate fitted from the decisions. It
     * stores nothing and activates nothing, whatever the result.
     *
     * @return array<string, mixed>
     */
    public function refitDry(string $profile): array
    {
        $labels = $this->linker->profile($profile)->asSystem()->unlogged()->labels();

        return (new ActiveTuning($this->store, $this->profiles))->refit($profile, '', $labels, dryRun: true);
    }

    /**
     * The fields the bulk form offers and the relations of the closed set (BulkCriteria::FIELD_RELATIONS), nothing else.
     *
     * @return array{fields: list<string>, relations: list<string>}
     */
    public function bulkChoices(string $profile): array
    {
        return ['fields' => array_keys($this->linker->profiles()[$profile]->compare), 'relations' => BulkCriteria::FIELD_RELATIONS];
    }

    /** A stable text of one bulk form (what a dry run must have seen for the apply button to unlock). @param array<string, mixed> $form */
    public function bulkSignature(string $profile, array $form, bool $undo): string
    {
        return hash('sha256', json_encode([$profile, $form, $undo], \JSON_THROW_ON_ERROR));
    }

    /**
     * One bulk decision through `LinkQuery::decideWhere()` as the demo's system actor: a dry run ($apply false) counts, an applied call decides
     * (or, with $undo, reverts the decisions of the pairs the criteria select, hand-made ones included).
     *
     * @param array{answer: string, min: string, max: string, rel: array<string, string>, note: string, pairs: int} $form
     *
     * @return array{applied: bool, undo: bool, answer: string, selected: int, changed: int, skipped: int, conflicts: int, min: float|null, max: float|null, shown: list<array{a: array<string, mixed>, b: array<string, mixed>}>}
     *
     * @throws InvalidQuery a missing bound, a bad number, a bad field, too many pairs
     */
    public function bulk(string $profile, array $form, bool $apply, bool $undo): array
    {
        if (!$this->decideAllowed) {
            throw new InvalidQuery('Decisions are off in this demo (DEMO_ALLOW_DECIDE=1 enables them).');
        }
        $decision = Decision::fromLabel($form['answer']);
        if ($decision === null) {
            throw new InvalidQuery('Choose the answer: same or different.');
        }
        $min = str_replace(',', '.', trim($form['min']));
        $max = str_replace(',', '.', trim($form['max']));
        if ($min === '' && $max === '') {
            throw new InvalidQuery('Give a probability bound: a lowest and/or a highest probability (for example from 0.97). A bulk decision never runs on all the review pairs at once.');
        }
        if ($form['pairs'] < 1 || $form['pairs'] > self::BULK_CAP) {
            throw new InvalidQuery(sprintf('Max pairs is a number from 1 to %d.', self::BULK_CAP));
        }
        $choices = $this->bulkChoices($profile);
        $fields = [];
        foreach ($form['rel'] as $field => $relation) {
            if ($relation === '' || $relation === 'any') {
                continue;
            }
            if (!in_array($field, $choices['fields'], true) || !in_array($relation, $choices['relations'], true)) {
                throw new InvalidQuery('Unknown field or relation.');
            }
            $fields[] = $field . ':' . $relation;
        }
        $criteria = BulkCriteria::parse(array_values(array_filter([$min === '' ? '' : '>=' . $min, $max === '' ? '' : '<=' . $max])), $fields);
        $outcome = $this->linker->profile($profile)->asSystem()->unlogged()->decideWhere($criteria, $decision, $form['note'] === '' ? 'demo' : $form['note'], $form['pairs'], $apply, $undo);
        $ids = [];
        foreach (array_slice($outcome->sample, 0, self::BULK_SHOWN) as $p) {
            $ids[] = (int) $p[0];
            $ids[] = (int) $p[1];
        }
        $rows = $this->records->records($profile, array_values(array_unique($ids)));
        $shown = [];
        foreach (array_slice($outcome->sample, 0, self::BULK_SHOWN) as $p) {
            $shown[] = ['a' => $rows[(int) $p[0]] ?? ['id' => $p[0]], 'b' => $rows[(int) $p[1]] ?? ['id' => $p[1]]];
        }

        return ['applied' => $outcome->applied, 'undo' => $outcome->undo, 'answer' => $decision->label(), 'selected' => $outcome->selected, 'changed' => $outcome->changed, 'skipped' => $outcome->skipped, 'conflicts' => $outcome->conflicts, 'min' => $outcome->minProbability, 'max' => $outcome->maxProbability, 'shown' => $shown];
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
