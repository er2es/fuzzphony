<?php

declare(strict_types=1);

/*
 * Benchmark of incremental record linkage (spec: incremental 4.6 order effects, 4.7 cost per event) on the generator's person table. A dev tool: it
 * changes nothing for an install without a linkage profile, and refuses any database whose name does not start with fz_scale or lk_.
 *
 *   php tools/linkage/incremental-bench.php --dsn=<pgsql dsn> --weights=<weights.person.json> [--k=1000] [--events=300] [--drain=3000] [--from-empty] [--seed=42] [--out=<file>]
 *
 * Prepare the database with scale-bench.php (--steps=gen,index,train: the weights.person.json it writes is the --weights file). Steps:
 *   drift     batch on all rows (reference) vs batch on N-k rows plus the incremental processing of the k rows put back; pairwise F1 against the truth
 *             (entity_id, read only here) and the share of clusters that are identical; --from-empty: incremental of every row against the same batch
 *   latency   per-event time (p50 / p95 / max) of k_events changes of each kind (update, new row, delete) on the live state, and the backlog drain rate
 *
 * The bench changes lk_person (rows held out and put back, names changed, rows added and deleted): run it on a throwaway database only.
 */

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/ScaleReport.php';
require __DIR__ . '/scale-bootstrap.php';

use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Incremental\IncrementalRun;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tools\Linkage\ScaleReport;

ini_set('memory_limit', '4G');
$o = getopt('', ['dsn:', 'weights:', 'k:', 'events:', 'drain:', 'seed:', 'out:', 'from-empty', 'prepare-latency', 'prepare-drift', 'latency-only', 'drift-only', 'ref-f1:']);
$dsn = (string) ($o['dsn'] ?? '');
ScaleReport::guardDsn($dsn);
$k = (int) ($o['k'] ?? 1000);
$events = (int) ($o['events'] ?? 300);
$drain = (int) ($o['drain'] ?? 3000);
$seed = (string) ($o['seed'] ?? '42');
$b = scale_bootstrap($dsn, false, false, true);
$connection = $b['connection'];
$fuzzphony = $b['fuzzphony'];
$names = $b['names'];
$weights = new InMemoryWeights();
$model = WeightsStore::decode(1, (string) file_get_contents((string) ($o['weights'] ?? '')))->model;
foreach (['person_inc', 'person_ref'] as $name) {
    $weights->set($name, null, new Weights(1, $model));
}
DedupeSchema::plan($names, $b['registry'], $fuzzphony)->apply($connection);
$batch = new DedupeRun($fuzzphony, $connection, $b['registry'], $weights);
$inc = new IncrementalRun($fuzzphony, $connection, $b['registry'], $weights);
$report = ['k' => $k, 'seed' => $seed];

$q = static fn(string $sql, array $p = []): mixed => $connection->fetchValue($sql, $p);
$reset = static function (string $profile) use ($connection, $names): void {
    foreach ([...DedupeSchema::objects(), ...($profile === 'person_inc' ? DedupeSchema::incrementalObjects() : [])] as $object) {
        $connection->execute('TRUNCATE ' . $names->linkageDedupe($profile, $object) . ' RESTART IDENTITY');
    }
    $connection->execute(sprintf('ALTER SEQUENCE %s RESTART', $names->linkageDedupe($profile, 'cluster_seq')));
};
/** @return array<int, int> id => cluster */
$clusters = static function (string $profile) use ($connection, $names): array {
    $out = [];
    foreach ($connection->fetchAll(sprintf('SELECT id, cluster_id FROM %s', $names->linkageDedupe($profile, 'clusters'))) as $r) {
        $out[Coerce::int($r['id'])] = Coerce::int($r['cluster_id']);
    }

    return $out;
};
/** @return array{float, float, float, int, int} pairwise precision, recall, F1, clusters, rows in clusters against the truth */
$score = static function (string $profile) use ($connection, $names): array {
    $c = $names->linkageDedupe($profile, 'clusters');
    $row = $connection->fetchAll(sprintf(
        'WITH m AS (SELECT c.cluster_id, p.entity_id FROM %s c JOIN lk_person p ON p.id = c.id),
              pr AS (SELECT coalesce(sum(n * (n - 1) / 2), 0) AS v FROM (SELECT count(*) AS n FROM m GROUP BY cluster_id) a),
              co AS (SELECT coalesce(sum(n * (n - 1) / 2), 0) AS v FROM (SELECT count(*) AS n FROM m GROUP BY cluster_id, entity_id) a),
              tr AS (SELECT coalesce(sum(n * (n - 1) / 2), 0) AS v FROM (SELECT count(*) AS n FROM lk_person GROUP BY entity_id) a)
         SELECT pr.v AS predicted, co.v AS correct, tr.v AS truth, (SELECT count(DISTINCT cluster_id) FROM m) AS clusters, (SELECT count(*) FROM m) AS rows FROM pr, co, tr',
        $c,
    ))[0];
    $p = (float) $row['predicted'] > 0 ? (float) $row['correct'] / (float) $row['predicted'] : 0.0;
    $r = (float) $row['truth'] > 0 ? (float) $row['correct'] / (float) $row['truth'] : 0.0;

    return [round($p, 5), round($r, 5), round($p + $r > 0 ? 2 * $p * $r / ($p + $r) : 0.0, 5), Coerce::int($row['clusters']), Coerce::int($row['rows'])];
};
/** The share of the reference's clusters that the other clustering has exactly, and of its rows in such clusters. */
$identical = static function (array $a, array $b): array {
    $part = static function (array $map): array {
        $by = [];
        foreach ($map as $id => $c) {
            $by[$c][] = $id;
        }
        $out = [];
        foreach ($by as $ids) {
            sort($ids);
            $out[implode(',', $ids)] = count($ids);
        }

        return $out;
    };
    $pa = $part($a);
    $pb = $part($b);
    $same = array_intersect_key($pa, $pb);

    return [count($pa) > 0 ? round(count($same) / count($pa), 4) : 1.0, array_sum($pa) > 0 ? round(array_sum($same) / array_sum($pa), 4) : 1.0];
};
$stats = static function (array $ms): array {
    sort($ms);

    return ['n' => count($ms), 'p50_ms' => round(ScaleReport::percentile($ms, 0.5), 2), 'p95_ms' => round(ScaleReport::percentile($ms, 0.95), 2), 'p99_ms' => round(ScaleReport::percentile($ms, 0.99), 2), 'max_ms' => round($ms === [] ? 0.0 : max($ms), 2), 'mean_ms' => round($ms === [] ? 0.0 : array_sum($ms) / count($ms), 2)];
};
$drainAll = static function (string $profile) use ($inc): array {
    $t = microtime(true);
    $events = 0;
    for ($i = 0; $i < 100_000; ++$i) {
        $r = $inc->cycle($profile, null, 600.0);
        if ($r->parked !== null) {
            throw new RuntimeException('parked: ' . $r->parked);
        }
        if ($r->failures > 0) {
            throw new RuntimeException('failed events: ' . implode(',', array_keys($r->failureClasses)));
        }
        $events += $r->changed();
        if ($r->changed() === 0 && !$r->busy) {
            break;
        }
    }

    return [$events, round(microtime(true) - $t, 2)];
};
$persons = static fn(): int => Coerce::int($q('SELECT count(*) FROM lk_person'));

if (isset($o['prepare-latency'])) { // candidate-cap study: a finished batch of person_inc, snapshot it as a template database afterwards
    $reset('person_inc');
    $batch->run('person_inc', null);
    exit(0);
}
$drift = isset($o['drift-only']);
$f1 = (float) ($o['ref-f1'] ?? 0);
$ref = [];
if (!$drift && !isset($o['latency-only'])) {
    fwrite(STDERR, "reference batch on all rows\n");
    $report['persons'] = $persons();
    $reset('person_ref');
    $t = microtime(true);
    $batch->run('person_ref', null);
    $report['reference_batch_s'] = round(microtime(true) - $t, 1);
    $ref = $clusters('person_ref');
    [$p, $r, $f1, $nc, $nr] = $score('person_ref');
    $report['reference'] = ['precision' => $p, 'recall' => $r, 'f1' => $f1, 'clusters' => $nc, 'rows' => $nr];
}

// ---- drift: batch on N-k rows + incremental of the k rows
if (isset($o['latency-only'])) {
    goto latency;
}
if (!$drift) {
    fwrite(STDERR, "hold $k rows out, batch on the rest\n");
    $connection->execute('DROP TABLE IF EXISTS lk_person_hold');
    $connection->execute(sprintf('CREATE TABLE lk_person_hold AS SELECT * FROM lk_person WHERE id IN (SELECT id FROM lk_person ORDER BY md5(CAST(id AS text) || :s) LIMIT %d)', $k), ['s' => $seed]);
    $held = array_map(static fn(array $r): int => Coerce::int($r['id']), $connection->fetchAll('SELECT id FROM lk_person_hold ORDER BY id'));
    $connection->execute('DELETE FROM lk_person WHERE id IN (SELECT id FROM lk_person_hold)');
    $fuzzphony->refresh('lk_people', $held);
    $reset('person_inc');
    $batch->run('person_inc', null);
    if (isset($o['prepare-drift'])) {
        echo json_encode(['ref_f1' => $f1, 'reference' => $report['reference'] ?? null]), "\n";
        exit(0);
    }
}
$held = array_map(static fn(array $r): int => Coerce::int($r['id']), $connection->fetchAll('SELECT id FROM lk_person_hold ORDER BY id'));
$connection->execute('INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT * FROM lk_person_hold');
$fuzzphony->refresh('lk_people', $held);
fwrite(STDERR, "incremental of the $k rows\n");
[$n, $secs] = $drainAll('person_inc');
$incClusters = $clusters('person_inc');
[$p, $r, $f1i, $nc, $nr] = $score('person_inc');
[$sameClusters, $sameRows] = $identical($ref, $incClusters);
$report['drift_k'] = ['events' => $n, 'seconds' => $secs, 'events_per_s' => $secs > 0 ? round($n / $secs, 1) : null, 'precision' => $p, 'recall' => $r, 'f1' => $f1i, 'f1_gap' => round(abs($f1 - $f1i), 5), 'clusters' => $nc, 'identical_clusters' => $sameClusters, 'rows_in_identical_clusters' => $sameRows];

if (isset($o['from-empty'])) {
    fwrite(STDERR, "incremental from empty\n");
    $reset('person_inc');
    [$n, $secs] = $drainAll('person_inc');
    $emptyClusters = $clusters('person_inc');
    [$p, $r, $f1e, $nc, $nr] = $score('person_inc');
    [$sameClusters, $sameRows] = $identical($ref, $emptyClusters);
    $report['drift_from_empty'] = ['events' => $n, 'seconds' => $secs, 'events_per_s' => $secs > 0 ? round($n / $secs, 1) : null, 'precision' => $p, 'recall' => $r, 'f1' => $f1e, 'f1_gap' => round(abs($f1 - $f1e), 5), 'clusters' => $nc, 'identical_clusters' => $sameClusters, 'rows_in_identical_clusters' => $sameRows];
    // the live state for the latency step: a batch run again (the from-empty state has no batch ledger)
    $reset('person_inc');
    $batch->run('person_inc', null);
}

if ($drift) {
    echo json_encode($report, \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION), "\n";
    exit(0);
}

// ---- latency on the live state
latency:
fwrite(STDERR, "per-event latency\n");
$run = $inc->runner('person_inc', null);
$sample = static fn(int $n, string $salt): array => array_map(static fn(array $r): int => Coerce::int($r['id']), $connection->fetchAll(sprintf('SELECT id FROM lk_person WHERE id < 100000000 ORDER BY md5(CAST(id AS text) || :s) LIMIT %d', $n), ['s' => $seed . $salt]));
$time = static function (array $keys) use ($run): array {
    $ms = [];
    foreach ($keys as $key) {
        $t = hrtime(true);
        $run([(string) $key]);
        $ms[] = (hrtime(true) - $t) / 1e6;
    }

    return $ms;
};
$lat = [];
$ids = $sample($events, 'u');
$connection->execute("UPDATE lk_person SET name = regexp_replace(name, '.$', 'x') WHERE id = ANY(CAST(:ids AS bigint[]))", ['ids' => '{' . implode(',', $ids) . '}']);
$fuzzphony->refresh('lk_people', $ids);
$lat['update'] = $stats($time($ids));
$lat['unchanged_recheck'] = $stats($time($ids)); // the same keys again: the fingerprint is the ledger's, nothing to do
$new = [];
$base = 900_000_000;
foreach (array_slice($sample($events, 'n'), 0, $events) as $i => $id) {
    $new[] = $base + $i;
}
$connection->execute(sprintf('INSERT INTO lk_person OVERRIDING SYSTEM VALUE SELECT %d + (row_number() OVER (ORDER BY s.id)) - 1, s.locale, s.name, s.birth_name, s.mother_name, s.birth_place, s.birth_date, s.tax_id, s.entity_id, s.flags FROM lk_person s WHERE s.id = ANY(CAST(:ids AS bigint[])) ORDER BY s.id', $base), ['ids' => '{' . implode(',', $sample($events, 'n')) . '}']);
$new = array_map(static fn(array $r): int => Coerce::int($r['id']), $connection->fetchAll('SELECT id FROM lk_person WHERE id >= 900000000 ORDER BY id'));
$fuzzphony->refresh('lk_people', $new);
$lat['new_row'] = $stats($time($new));
$gone = $sample($events, 'd');
$connection->execute('DELETE FROM lk_person WHERE id = ANY(CAST(:ids AS bigint[]))', ['ids' => '{' . implode(',', $gone) . '}']);
$fuzzphony->refresh('lk_people', $gone);
$lat['delete'] = $stats($time($gone));
$report['latency'] = $lat;

// ---- backlog drain through the cycle (a bulk of changes)
$bulk = $sample($drain, 'b');
$connection->execute("UPDATE lk_person SET name = regexp_replace(name, '.$', 'y') WHERE id = ANY(CAST(:ids AS bigint[]))", ['ids' => '{' . implode(',', $bulk) . '}']);
$fuzzphony->refresh('lk_people', $bulk);
[$n, $secs] = $drainAll('person_inc');
$report['drain'] = ['events' => $n, 'seconds' => $secs, 'events_per_s' => $secs > 0 ? round($n / $secs, 1) : null];
$report['tables_mb'] = [];
foreach (['rows', 'membership_log', 'pairs', 'clusters'] as $object) {
    $report['tables_mb'][$object] = round(Coerce::int($q(sprintf("SELECT pg_total_relation_size('%s')", $names->linkageDedupe('person_inc', $object)))) / 1048576, 1);
}

// restore the table
$connection->execute('DELETE FROM lk_person WHERE id >= 900000000');
$json = json_encode($report, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION);
if (isset($o['out']) && is_string($o['out'])) {
    file_put_contents($o['out'], $json . "\n");
}
echo $json, "\n";
