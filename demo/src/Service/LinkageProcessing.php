<?php

declare(strict_types=1);

namespace App\Service;

use App\Linkage\Tables;
use Doctrine\DBAL\Connection as Dbal;
use Doctrine\DBAL\Exception as DbalException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the Processing page shows: how the linkage data of this stack was processed. The numbers come from the run ledger of each profile
 * (the stats of its last finished batch run: keys, candidate pairs, vetoes, review pairs, clusters, the seconds of each phase), the weights table
 * (version, rows, iterations) and `public.demo_lk_processing`, the one table docker/init.sh writes for what the library does not record (the
 * wall time of the training and of the dedupe, and the workers of the dedupe). Nothing is computed here that the run did not store, apart from a
 * row count and one small sample, cached per run.
 */
final readonly class LinkageProcessing
{
    /** The cluster sizes the histogram is drawn in (a size above the last bucket joins it). */
    private const array BUCKETS = ['1' => [1, 1], '2' => [2, 2], '3' => [3, 3], '4' => [4, 4], '5' => [5, 5], '6-10' => [6, 10], '11+' => [11, \PHP_INT_MAX]];

    public function __construct(
        private Dbal $dbal,
        private Linkage $linkage,
        private LinkageRuns $runs,
        private ReviewDesk $review,
        private Tables $tables,
        #[Autowire(service: 'app.linkage_cache')] private CacheItemPoolInterface $cache,
    ) {}

    /**
     * @return array<string, array{label: string, rows: int, train: array<string, mixed>|null, run: array<string, mixed>|null, sample: array<string, mixed>|null}>
     */
    public function report(): array
    {
        $timings = $this->timings();
        $out = [];
        foreach (['person', 'company'] as $profile) {
            $weights = $this->linkage->weights($profile);
            $train = $timings['train'][$profile] ?? null;
            $run = $this->runs->lastRun($profile);
            $out[$profile] = [
                'label' => Linkage::PROFILES[$profile]['label'],
                'rows' => (int) $this->dbal->fetchOne('SELECT count(*) FROM ' . Linkage::PROFILES[$profile]['table']),
                'train' => $weights === null ? null : [
                    'seconds' => $train === null ? null : (float) $train['seconds'],
                    'version' => $weights['version'], 'trained_at' => $weights['trained_at'], 'rows' => $weights['rows'],
                    'iterations' => $weights['iterations'], 'converged' => $weights['converged'],
                ],
                'run' => $run === null ? null : $this->describe($run, $timings['dedupe'][$profile] ?? null),
                'sample' => $run === null ? null : $this->sample($profile, $run['id']),
            ];
        }

        return $out;
    }

    /**
     * @param array{id: int, status: string, started: string, finished: string|null, stats: array<string, mixed>} $run
     * @param array<string, mixed>|null $timing
     *
     * @return array<string, mixed>
     */
    private function describe(array $run, ?array $timing): array
    {
        $stats = $run['stats'];
        $seconds = [];
        foreach (is_array($stats['seconds'] ?? null) ? $stats['seconds'] : [] as $phase => $sec) {
            $seconds[(string) $phase] = (float) $sec;
        }
        $buckets = array_map(static fn(): int => 0, self::BUCKETS);
        foreach (is_array($stats['histogram'] ?? null) ? $stats['histogram'] : [] as $size => $count) {
            foreach (self::BUCKETS as $label => [$from, $to]) {
                if ((int) $size >= $from && (int) $size <= $to) {
                    $buckets[$label] += (int) $count;
                }
            }
        }
        // the run stores the clusters of two or more rows: the single rows are what no other row joined
        $buckets['1'] = max(0, (int) ($stats['rows'] ?? 0) - (int) ($stats['clustered_rows'] ?? 0));
        $top = max(1, ...array_values($buckets));
        $histogram = [];
        foreach ($buckets as $label => $count) { // bar widths on a log scale, as on the Clusters tab
            $histogram[$label] = ['count' => $count, 'pct' => round(log(1 + $count) / log(1 + $top) * 100, 1)];
        }

        return [
            'id' => $run['id'], 'finished' => (string) ($run['finished'] ?? $run['started']), 'seconds' => $seconds, 'stats' => $stats, 'histogram' => $histogram,
            'workers' => $timing === null ? null : (int) $timing['workers'], 'wall' => $timing === null ? null : (float) $timing['seconds'],
        ];
    }

    /** @return array{train: array<string, array<string, mixed>>, dedupe: array<string, array<string, mixed>>} the rows init recorded (none on a stack from before this page) */
    private function timings(): array
    {
        $out = ['train' => [], 'dedupe' => []];

        try {
            foreach ($this->dbal->fetchAllAssociative('SELECT step, profile, seconds, workers, rows_in FROM public.demo_lk_processing') as $row) {
                $out[(string) $row['step']][(string) $row['profile']] = $row;
            }
        } catch (DbalException) {
            // the table is created by init: an older volume has none, and the page then says "not recorded"
        }

        return $out;
    }

    /**
     * One cluster of three rows and the most uncertain review pair of the run, cached per run id.
     *
     * @return array{cluster: list<array<string, mixed>>, cluster_id: int|null, pair: array<string, mixed>|null}
     */
    private function sample(string $profile, int $runId): array
    {
        $item = $this->cache->getItem(sprintf('processing_sample1_%s_%d', $profile, $runId));
        if ($item->isHit()) {
            /** @var array{cluster: list<array<string, mixed>>, cluster_id: int|null, pair: array<string, mixed>|null} */
            return $item->get();
        }
        $clusters = $this->tables->find($profile, 'clusters');
        $id = $clusters === null ? null : $this->dbal->fetchOne(sprintf("SELECT cluster_id FROM %s WHERE tenant = '' GROUP BY cluster_id HAVING count(*) = 3 ORDER BY cluster_id LIMIT 1", $clusters));
        $queue = $this->review->review($profile);
        $out = [
            'cluster' => is_int($id) || is_string($id) ? $this->runs->members($profile, (int) $id) : [],
            'cluster_id' => is_int($id) || is_string($id) ? (int) $id : null,
            'pair' => $queue['pairs'][0] ?? null,
        ];
        $item->set($out);
        $item->expiresAfter(86400);
        $this->cache->save($item);

        return $out;
    }
}
