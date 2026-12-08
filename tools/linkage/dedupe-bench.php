<?php

declare(strict_types=1);

/*
 * Batch dedupe on the generator's tables, measured against the truth (spec 8 (d)): pairwise precision/recall/F1 and B-cubed of the
 * clusters, the cluster size histogram next to the truth's, giant clusters (> cap), the time per phase, pairs scored, and the pair
 * completeness of the set-based keys (true pairs that share a key, overall and among the true pairs the lookup's blocking finds).
 *
 *   php tools/linkage/dedupe-bench.php [--setup] [--profile=person] [--cap=50] [--veto=0.5] [--block-cap=500] [--match=0.99]
 *        [--review=0.5] [--batch=20000] [--sample=20000] [--random-pairs=200000] [--weights=<file>] [--priors] [--lookup=1000] [--json] [--resume] [--workers=N]
 *   (env FUZZPHONY_LINKAGE_DSN; the tables come from generate.sql; --weights caches the trained model in a file so a tuning rerun
 *   skips the training)
 *
 * entity_id is read only by the measurements here, never by the dedupe run.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\BlockKeys;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Dedupe\ScorePartition;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

ini_set('memory_limit', '2G');
$options = getopt('', ['setup', 'profile:', 'cap:', 'veto:', 'block-cap:', 'match:', 'review:', 'batch:', 'sample:', 'random-pairs:', 'weights:', 'priors', 'lookup:', 'json', 'resume', 'workers:', 'score-part:']);
$workers = max(1, (int) ($options['workers'] ?? 1)); // the score phase in N child processes of this script (the output is the same)
$forward = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => preg_match('/^--(workers|score-part|setup|json|resume)/', $a) !== 1));
$opt = static fn(string $name, string $default): string => isset($options[$name]) && is_string($options[$name]) ? $options[$name] : $default;
$env = getenv('FUZZPHONY_LINKAGE_DSN');
$dsn = is_string($env) && $env !== '' ? $env : 'pgsql:host=127.0.0.1;port=55437;dbname=fz_test;user=postgres;password=pw';
$connection = new PdoConnection(new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));

$people = IndexDefinition::builder('lk_people')
    ->fromQuery("SELECT id, name, birth_name, mother_name, birth_place, birth_date, regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id FROM lk_person")
    ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
    ->filter('birth_date', 'date')->filter('tax_id', 'string')->language('simple')->sync('manual')->build();
$companies = IndexDefinition::builder('lk_companies')
    ->fromQuery("SELECT id, name, city, regexp_replace(coalesce(tax_number, ''), '[^0-9]', '', 'g') AS tax_number, upper(regexp_replace(coalesce(reg_number, ''), '[^0-9A-Za-z]', '', 'g')) AS reg_number FROM lk_company")
    ->field('name', 'A', fuzzy: true)->field('city', 'C', fuzzy: true)
    ->filter('tax_number', 'string')->filter('reg_number', 'string')->language('simple')->sync('manual')->build();
$dedupe = ['max_cluster_size' => (int) $opt('cap', '50'), 'veto' => (float) $opt('veto', '0.5'), 'block_cap' => (int) $opt('block-cap', '500')];
$thresholds = ['match' => (float) $opt('match', '0.99'), 'review' => (float) $opt('review', '0.5')];
$profiles = [
    'person' => [
        'index' => 'lk_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
            'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'thresholds' => $thresholds, 'dedupe' => $dedupe,
    ],
    'company' => [
        'index' => 'lk_companies', 'locales' => ['hu', 'en'],
        'compare' => ['name' => 'company_name', 'tax_number' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_number'], 'reg_number' => ['comparator' => 'identifier', 'scheme' => 'hu.company_reg'], 'city' => 'place'],
        'block' => ['tax_number', 'reg_number', 'name'],
        'thresholds' => $thresholds, 'dedupe' => $dedupe,
    ],
];
$tables = ['person' => 'lk_person', 'company' => 'lk_company'];
$definitions = array_values(array_map(static fn(string $name, array $config): ProfileDefinition => ProfileLoader::fromArray($name, $config), array_keys($profiles), $profiles));
$names = new Names();
$fuzzphony = new Fuzzphony(new PostgresEngine($connection, indexRequirements: new LinkageIndexes(static fn(): array => $definitions)), new IndexRegistry([$people, $companies]));
$registry = new ProfileRegistry($fuzzphony->registry());
foreach ($definitions as $definition) {
    $registry->register($definition, 'dedupe-bench');
}
if (isset($options['setup'])) {
    $started = microtime(true);
    $fuzzphony->schema()->apply($connection);
    $fuzzphony->reindex('lk_people');
    $fuzzphony->reindex('lk_companies');
    printf("setup (schema + reindex of both): %.1f s\n", microtime(true) - $started);
}
DedupeSchema::plan($names, $registry, $fuzzphony)->apply($connection);

$only = $opt('profile', '');
$report = [];
foreach ($tables as $profile => $table) {
    if ($only !== '' && $only !== $profile) {
        continue;
    }
    $definition = $registry->get($profile);
    $comparators = ComparatorFactory::build($definition, PackLoader::load($definition->locales));
    $file = isset($options['weights']) ? $opt('weights', '') . '.' . $profile . '.json' : null;
    $trainSeconds = null;
    if (isset($options['priors'])) {
        $model = Model::fromPriors($comparators);
    } elseif ($file !== null && is_file($file)) {
        $model = WeightsStore::decode(1, (string) file_get_contents($file))->model;
    } else {
        $started = microtime(true);
        $result = (new Trainer($fuzzphony, $connection, $registry))->train($profile, null, new TrainOptions(sample: (int) $opt('sample', '20000'), randomPairs: (int) $opt('random-pairs', '200000')));
        $trainSeconds = round(microtime(true) - $started, 1);
        $model = $result->model;
        if ($file !== null) {
            file_put_contents($file, json_encode(WeightsStore::encode($model, $result->hashes), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
        }
    }
    $weights = (new InMemoryWeights())->set($profile, null, new Weights(1, $model));
    $memory = memory_get_peak_usage(true);
    $started = microtime(true);
    if (isset($options['score-part'])) { // a child of --workers
        (new DedupeRun($fuzzphony, $connection, $registry, $weights))->scorePart($profile, null, ScorePartition::parse($opt('score-part', '')), new DedupeOptions(batch: (int) $opt('batch', '20000')));
        exit(0);
    }
    $worker = $workers > 1 ? static fn(int $p, int $of): array => [\PHP_BINARY, __FILE__, ...$forward, '--score-part=' . ($p + 1) . '/' . $of] : null;
    $run = (new DedupeRun($fuzzphony, $connection, $registry, $weights))->run($profile, null, new DedupeOptions(batch: (int) $opt('batch', '20000'), resume: isset($options['resume']), restart: !isset($options['resume']), workers: $workers, workerCommand: $worker));
    $seconds = round(microtime(true) - $started, 1);
    $s = $run->stats;

    // the clusters against the truth: every row, a row outside a cluster is a cluster of its own
    $clusters = $names->linkageDedupe($profile, 'clusters');
    $m = $connection->fetchAll(sprintf(
        <<<'SQL'
            WITH m AS (SELECT t.id, t.entity_id, coalesce(c.cluster_id, -t.id) AS cl FROM %1$s t LEFT JOIN %2$s c ON c.id = t.id),
                 ce AS (SELECT cl, entity_id, count(*) AS n FROM m GROUP BY 1, 2),
                 cs AS (SELECT cl, count(*) AS n FROM m GROUP BY 1),
                 es AS (SELECT entity_id, count(*) AS n FROM m GROUP BY 1)
            SELECT (SELECT count(*) FROM m) AS total,
                   (SELECT sum(n * (n - 1) / 2) FROM ce) AS correct, (SELECT sum(n * (n - 1) / 2) FROM cs) AS predicted, (SELECT sum(n * (n - 1) / 2) FROM es) AS truth,
                   (SELECT sum(ce.n * ce.n / cs.n::float8) FROM ce JOIN cs USING (cl)) AS b3p, (SELECT sum(ce.n * ce.n / es.n::float8) FROM ce JOIN es USING (entity_id)) AS b3r,
                   (SELECT json_object_agg(n, k ORDER BY n) FROM (SELECT n, count(*) AS k FROM cs GROUP BY n) h) AS sizes,
                   (SELECT json_object_agg(n, k ORDER BY n) FROM (SELECT n, count(*) AS k FROM es GROUP BY n) h) AS truth_sizes,
                   (SELECT count(*) FROM cs WHERE n > %3$d) AS giant
            SQL,
        $table,
        $clusters,
        $dedupe['max_cluster_size'],
    ))[0];
    $total = Coerce::int($m['total']);
    $p = Coerce::float($m['correct']) / max(1.0, Coerce::float($m['predicted']));
    $r = Coerce::float($m['correct']) / max(1.0, Coerce::float($m['truth']));
    $b3p = Coerce::float($m['b3p']) / $total;
    $b3r = Coerce::float($m['b3r']) / $total;

    // pair completeness of the keys (the cap and the split by year as in the pair phase): overall, and among the lookup's true pairs
    [$select, $columns, $alt] = (new Blocking($fuzzphony->definition($definition->index), $names, $definition, PackLoader::load($definition->locales)))->select($definition->fields());
    $keys = new BlockKeys($definition, PackLoader::load($definition->locales));
    $blocks = [];
    $entity = [];
    foreach ($connection->fetchAll(sprintf('SELECT %s, t.entity_id FROM %s s JOIN %s t ON t.id = s.id', $select, $names->sidecar($fuzzphony->definition($definition->index)), $table)) as $row) {
        $text = static fn(mixed $v): ?string => $v === null || trim(Coerce::str($v)) === '' ? null : trim(Coerce::str($v));
        $id = Coerce::int($row['k']);
        $entity[$id] = Coerce::int($row['entity_id']);
        foreach ($keys->of(array_map(static fn(string $c): ?string => $text($row[$c]), $columns), array_map(static fn(string $c): ?string => $text($row[$c]), $alt)) as [$kind, $key, $sub]) {
            $blocks[$kind . '|' . $key][$sub][] = $id;
        }
    }
    $covered = [];
    $perKind = [];
    foreach ($blocks as $name => $block) {
        $all = array_merge(...array_values($block));
        $groups = count($all) <= $dedupe['block_cap'] ? [$all] : array_filter($block, static fn(array $ids, int|string $sub): bool => $sub !== '' && count($ids) <= $dedupe['block_cap'], \ARRAY_FILTER_USE_BOTH);
        foreach ($groups as $ids) {
            $kind = strstr($name, '|', true);
            $perKind[$kind] = ($perKind[$kind] ?? 0) + intdiv(count($ids) * (count($ids) - 1), 2);
            $byEntity = [];
            foreach ($ids as $id) {
                $byEntity[$entity[$id]][] = $id;
            }
            foreach ($byEntity as $same) {
                sort($same);
                for ($i = 0, $n = count($same); $i < $n; ++$i) {
                    for ($j = $i + 1; $j < $n; ++$j) {
                        $covered[$same[$i] . ':' . $same[$j]] = true;
                    }
                }
            }
        }
    }
    unset($blocks);
    $completeness = count($covered) / max(1.0, Coerce::float($m['truth']));
    // the lookup's blocking on a sample of rows with a duplicate: its true candidates, and how many of those pairs share a key
    $linker = new Linker($fuzzphony, $registry, $weights);
    $found = $shared = 0;
    foreach ($connection->fetchAll(sprintf('SELECT %s FROM %s s WHERE s.id IN (SELECT id FROM %s t WHERE EXISTS (SELECT 1 FROM %3$s o WHERE o.entity_id = t.entity_id AND o.id <> t.id) ORDER BY md5(id::text) LIMIT %d)', $select, $names->sidecar($fuzzphony->definition($definition->index)), $table, (int) $opt('lookup', '1000'))) as $row) {
        $probe = [];
        foreach ($columns as $field => $c) {
            if (is_string($row[$c]) && trim($row[$c]) !== '') {
                $probe[$field] = $row[$c];
            }
        }
        $id = Coerce::int($row['k']);
        foreach ($linker->profile($profile)->asSystem()->unlogged()->includeNonMatches()->limit(100)->match($probe)->candidates as $c) {
            $other = (int) $c->id;
            if ($other !== $id && $entity[$other] === $entity[$id]) {
                ++$found;
                $shared += isset($covered[min($id, $other) . ':' . max($id, $other)]) ? 1 : 0;
            }
        }
    }

    $report[$profile] = [
        'rows' => $total, 'train_s' => $trainSeconds, 'run_s' => $seconds, 'seconds' => $s['seconds'], 'candidates' => Coerce::int($s['candidates'] ?? 0), 'pairs_stored' => Coerce::int($s['pairs_stored'] ?? 0),
        'edges' => Coerce::int($s['edges'] ?? 0), 'vetoes' => Coerce::int($s['vetoes'] ?? 0), 'guard_cuts' => Coerce::int($s['guard_cuts'] ?? 0), 'review' => Coerce::int($s['review'] ?? 0), 'giant_blocks' => Coerce::int($s['giant_blocks'] ?? 0), 'giant_blocks_skipped' => Coerce::int($s['giant_blocks_skipped'] ?? 0),
        'pairwise' => ['precision' => round(100 * $p, 2), 'recall' => round(100 * $r, 2), 'f1' => round(200 * $p * $r / max(1e-9, $p + $r), 2)],
        'bcubed' => ['precision' => round(100 * $b3p, 2), 'recall' => round(100 * $b3r, 2), 'f1' => round(200 * $b3p * $b3r / max(1e-9, $b3p + $b3r), 2)],
        'giant_clusters' => Coerce::int($m['giant']), 'largest' => Coerce::int($s['largest_cluster'] ?? 0),
        'sizes' => json_decode(Coerce::str($m['sizes']), true), 'truth_sizes' => json_decode(Coerce::str($m['truth_sizes']), true),
        'key_completeness' => round(100 * $completeness, 2), 'keys_vs_lookup' => round(100 * $shared / max(1, $found), 2), 'lookup_true_pairs' => $found, 'pairs_per_kind' => $perKind,
        'php_peak_mb' => round(max($memory, memory_get_peak_usage(true)) / 1048576),
    ];
    if (!isset($options['json'])) {
        $x = $report[$profile];
        printf("%s: %d rows, run %.1f s %s, candidates %d, stored %d (edges %d, vetoes %d), guard cuts %d, review %d, giant blocks %d (skipped %d)\n", $profile, $total, $seconds, json_encode($s['seconds']), $x['candidates'], $x['pairs_stored'], $x['edges'], $x['vetoes'], $x['guard_cuts'], $x['review'], $x['giant_blocks'], $x['giant_blocks_skipped']);
        printf("  pairwise P/R/F1 %.2f / %.2f / %.2f   B-cubed P/R/F1 %.2f / %.2f / %.2f   giant clusters %d, largest %d\n", $x['pairwise']['precision'], $x['pairwise']['recall'], $x['pairwise']['f1'], $x['bcubed']['precision'], $x['bcubed']['recall'], $x['bcubed']['f1'], $x['giant_clusters'], $x['largest']);
        printf("  key completeness %.2f %% of all true pairs, %.2f %% of the lookup's %d true pairs; PHP peak %d MB\n", $x['key_completeness'], $x['keys_vs_lookup'], $found, $x['php_peak_mb']);
        printf("  sizes %s\n  truth %s\n", json_encode($x['sizes']), json_encode($x['truth_sizes']));
    }
}
if (isset($options['json'])) {
    echo json_encode($report, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR), "\n";
}
