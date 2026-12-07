<?php

declare(strict_types=1);

/*
 * Real-data record-linkage benchmark (experimental, local only, never in CI).
 *
 *   FUZZPHONY_BENCH_DSN='pgsql:host=127.0.0.1;port=55448;dbname=fz_bench;user=postgres;password=pw' \
 *   php tools/linkage/real/bench.php <ncvoters|musicbrainz|affiliations> [--rows=100000] [--seed=42] [--workers=1] [--cache=DIR] [--file=ARCHIVE]
 *        [--sample=20000] [--random-pairs=200000] [--match=0.95] [--review=0.5] [--out=DIR] [--allow-ci] [--purge] [--check] [--update-baseline] [--skip-sweep] [--skip-pc]
 *
 * Downloads the dataset into a cache dir outside the repo (FUZZPHONY_BENCH_CACHE, default var/bench-cache, git-ignored), checks its sha256,
 * subsamples whole true clusters (seeded), loads them into the schema of the DSN's database (ALL of `public` is dropped: the database name
 * must start with "fz_bench"), trains unsupervised (no label is read), dedupes through the public pipeline and scores the clusters against
 * the truth. Output: results/<dataset>-<rows>-<seed>.json (metrics, timings, environment) and .md. The truth is read only by the scoring.
 * Details: tools/linkage/real/DATASETS.md and docs/linkage-accuracy.md.
 */

require __DIR__ . '/../../../vendor/autoload.php';
require __DIR__ . '/ClusterScorer.php';
require __DIR__ . '/Baseline.php';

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
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

ini_set('memory_limit', '4G');
// getopt() stops at the first positional argument, so the options are parsed here: <dataset> --key=value --flag
$options = [];
$dataset = '';
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $arg, $m) === 1) {
        $options[$m[1]] = $m[2] ?? false;
    } elseif ($dataset === '') {
        $dataset = $arg;
    }
}
$opt = static fn(string $name, string $default): string => isset($options[$name]) && is_string($options[$name]) ? $options[$name] : $default;
if (getenv('CI') !== false && getenv('CI') !== '' && !isset($options['allow-ci'])) {
    fwrite(\STDERR, "The real-data benchmark never runs in CI (env CI is set). Pass --allow-ci only if you know what you do.\n");
    exit(2);
}
$mappingFile = __DIR__ . '/mappings/' . basename($dataset) . '.php';
if ($dataset === '' || !is_file($mappingFile)) {
    fwrite(\STDERR, 'Usage: php bench.php <' . implode('|', array_map(static fn(string $f): string => basename($f, '.php'), glob(__DIR__ . '/mappings/*.php') ?: [])) . "> [--rows=N] [--seed=N] [--workers=N] [--cache=DIR] [--file=ARCHIVE]\n");
    exit(2);
}
/** @var array<string, mixed> $map */
$map = require $mappingFile;
$seed = (int) $opt('seed', '42');
$rows = (int) $opt('rows', (string) $map['default_rows']);
$workers = max(1, (int) $opt('workers', '1'));
$cache = $opt('cache', (string) (getenv('FUZZPHONY_BENCH_CACHE') ?: __DIR__ . '/../../../var/bench-cache'));
$out = $opt('out', __DIR__ . '/results');
$dsn = (string) getenv('FUZZPHONY_BENCH_DSN');
if (preg_match('/dbname=fz_bench\w*/', $dsn) !== 1) {
    fwrite(\STDERR, "FUZZPHONY_BENCH_DSN must point to a throwaway database whose name starts with fz_bench (the schema public is dropped).\n");
    exit(2);
}
$pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$connection = new PdoConnection($pdo);
$names = new Names();
$child = isset($options['score-part']);

// ---- the dataset -> rb_data (a child process of --workers finds it there)
$timings = [];
$sha = (string) $map['archive']['sha256'];
if (!$child) {
    $started = microtime(true);
    $dir = $cache . '/' . $dataset;
    $archive = $dir . '/' . $map['archive']['file'];
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
        throw new RuntimeException('cannot create ' . $dir);
    }
    if (isset($options['file'])) {
        copy($opt('file', ''), $archive);
    }
    if (!is_file($archive)) {
        fwrite(\STDERR, "downloading {$map['archive']['url']}\n");
        if (!copy($map['archive']['url'], $archive . '.part')) {
            throw new RuntimeException('download failed; fetch it by hand and pass --file=');
        }
        rename($archive . '.part', $archive);
    }
    if (hash_file('sha256', $archive) !== $sha) {
        throw new RuntimeException('sha256 mismatch for ' . $archive . ' (expected ' . $sha . '); remove the file or pass the right --file=');
    }
    $extract = $dir . '/extract';
    if (!isset($map['plain_file']) && !is_dir($extract)) {
        mkdir($extract, 0777, true);
        if (str_ends_with($archive, '.zip')) {
            $zip = new ZipArchive();
            $zip->open($archive);
            $zip->extractTo($extract);
            $zip->close();
        } else {
            (new PharData($archive))->extractTo($extract, null, true);
        }
    }
    $timings['download_extract_s'] = round(microtime(true) - $started, 1);

    $started = microtime(true);
    $pdo->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
    $cols = $map['columns'];
    $pdo->exec('CREATE UNLOGGED TABLE rb_raw (rid bigint GENERATED ALWAYS AS IDENTITY, truth text NOT NULL, src smallint NOT NULL, ' . implode(', ', array_map(static fn(string $c): string => $c . ' text', $cols)) . ')');
    $escape = static fn(?string $v): string => $v === null || trim($v) === '' ? '\N' : strtr(str_replace("\0", '', mb_convert_encoding($v, 'UTF-8', 'UTF-8')), ['\\' => '\\\\', "\t" => ' ', "\n" => ' ', "\r" => ' ']);
    $buffer = [];
    $flush = static function () use (&$buffer, $pdo, $cols): void {
        if ($buffer !== []) {
            $pdo->pgsqlCopyFromArray('rb_raw (truth, src, ' . implode(', ', $cols) . ')', $buffer);
            $buffer = [];
        }
    };
    $loaded = 0;
    foreach ($map['rows']($extract, $archive) as $row) {
        $buffer[] = implode("\t", array_map(static fn(mixed $v): string => $escape($v === null ? null : (string) $v), $row)) . "\n";
        if (count($buffer) >= 20000) {
            $flush();
        }
        ++$loaded;
    }
    $flush();
    $total = (int) $pdo->query('SELECT count(*) FROM rb_raw')->fetchColumn();
    $limit = $rows > 0 && $rows < $total ? $rows : $total;
    // whole true clusters in a seeded hash order until the row target is reached; ids are a seeded shuffle (no order carries the truth)
    $pdo->exec(sprintf(
        <<<'SQL'
            CREATE TABLE rb_data AS
            WITH c AS (SELECT truth, count(*) AS n, md5(%1$s || ':' || truth) AS h FROM rb_raw GROUP BY truth),
                 o AS (SELECT truth, sum(n) OVER (ORDER BY h, truth) AS cum FROM c),
                 keep AS (SELECT truth FROM o WHERE cum <= %2$d)
            SELECT CAST(row_number() OVER (ORDER BY md5(%1$s || ':' || r.rid::text)) AS int) AS id, dense_rank() OVER (ORDER BY r.truth) AS entity, r.truth AS truth_key, r.src, %3$s
            FROM rb_raw r JOIN keep USING (truth)
            SQL,
        $pdo->quote((string) $seed),
        $limit,
        implode(', ', array_map(static fn(string $c): string => 'r.' . $c, $cols)),
    ));
    $pdo->exec('ALTER TABLE rb_data ADD PRIMARY KEY (id); DROP TABLE rb_raw; ANALYZE rb_data');
    $timings['load_s'] = round(microtime(true) - $started, 1);
    if (isset($options['purge'])) {
        exec('rm -rf ' . escapeshellarg($dir));
    }
}

// ---- the index and the profile
$spec = $map['index'];
$builder = IndexDefinition::builder('rb_data')->fromQuery($spec['query']);
foreach ($spec['fields'] as $field => [$weight, $fuzzy]) {
    $builder->field($field, $weight, fuzzy: $fuzzy);
}
foreach ($spec['filters'] as $filter => $type) {
    $builder->filter($filter, $type);
}
$index = $builder->language('simple')->sync('manual')->build();
$thresholds = ['match' => (float) $opt('match', '0.95'), 'review' => (float) $opt('review', '0.5')];
$dedupe = ['max_cluster_size' => 50, 'veto' => 0.5, 'block_cap' => 500];
$config = ['index' => 'rb_data', ...$map['profile'], 'thresholds' => $thresholds, 'dedupe' => $dedupe];
$definition = ProfileLoader::fromArray('bench', $config);
$fuzzphony = new Fuzzphony(new PostgresEngine($connection, indexRequirements: new LinkageIndexes(static fn(): array => [$definition])), new IndexRegistry([$index]));
$registry = new ProfileRegistry($fuzzphony->registry());
$registry->register($definition, 'real-bench');
$weightsFile = $opt('weights', sys_get_temp_dir() . '/fz-real-bench-' . $dataset . '-' . getmypid() . '.json');

if ($child) { // a score worker: the model comes from the parent's file
    $model = WeightsStore::decode(1, (string) file_get_contents($weightsFile))->model;
    $weights = (new InMemoryWeights())->set('bench', null, new Weights(1, $model));
    (new DedupeRun($fuzzphony, $connection, $registry, $weights))->scorePart('bench', null, ScorePartition::parse($opt('score-part', '')), new DedupeOptions(batch: (int) $opt('batch', '20000')));
    exit(0);
}

$started = microtime(true);
$fuzzphony->schema()->apply($connection);
$fuzzphony->reindex('rb_data');
DedupeSchema::plan($names, $registry, $fuzzphony)->apply($connection);
$timings['index_s'] = round(microtime(true) - $started, 1);
$n = (int) $pdo->query('SELECT count(*) FROM rb_data')->fetchColumn();

$started = microtime(true);
$result = (new Trainer($fuzzphony, $connection, $registry))->train('bench', null, new TrainOptions(sample: (int) $opt('sample', '20000'), randomPairs: (int) $opt('random-pairs', '200000')));
$timings['train_s'] = round(microtime(true) - $started, 1);
file_put_contents($weightsFile, json_encode(WeightsStore::encode($result->model, $result->hashes), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
$weights = (new InMemoryWeights())->set('bench', null, new Weights(1, $result->model));

$started = microtime(true);
$forward = ['--weights=' . $weightsFile, ...array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => preg_match('/^--(workers|score-part|weights|purge|file|out)/', $a) !== 1))];
$worker = $workers > 1 ? static fn(int $p, int $of): array => [\PHP_BINARY, __FILE__, ...$forward, '--score-part=' . ($p + 1) . '/' . $of] : null;
$run = (new DedupeRun($fuzzphony, $connection, $registry, $weights))->run('bench', null, new DedupeOptions(batch: 20000, restart: true, workers: $workers, workerCommand: $worker));
$timings['dedupe_s'] = round(microtime(true) - $started, 1);
$stats = $run->stats;
@unlink($weightsFile);

// ---- scoring against the truth
$truth = [];
foreach ($connection->fetchAll('SELECT id, entity FROM rb_data') as $row) {
    $truth[Coerce::int($row['id'])] = Coerce::int($row['entity']);
}
$cluster = [];
foreach ($connection->fetchAll(sprintf('SELECT id, cluster_id FROM %s', $names->linkageDedupe('bench', 'clusters'))) as $row) {
    $cluster[Coerce::int($row['id'])] = Coerce::int($row['cluster_id']);
}
$metrics = ClusterScorer::score($cluster, $truth);
$ids = array_keys($truth);

// the review band: how many pairs, how many truly the same, and the two bracketing F1 values of a manual review
$review = [];
foreach ($connection->fetchAll(sprintf('SELECT a, b FROM %s', $names->linkageDedupe('bench', 'review'))) as $row) {
    $review[] = [Coerce::int($row['a']), Coerce::int($row['b'])];
}
$reviewSame = count(array_filter($review, static fn(array $p): bool => $truth[$p[0]] === $truth[$p[1]]));
$merged = ClusterScorer::components($ids, array_merge(
    array_map(static fn(int $id): array => [$id, $cluster[$id] ?? $id], array_keys($cluster)),
    $review,
));
// cluster ids are not row ids: map them to a row of the cluster first
$firstOf = [];
foreach ($cluster as $id => $c) {
    $firstOf[$c] ??= $id;
}
$edges = [];
foreach ($cluster as $id => $c) {
    $edges[] = [$id, $firstOf[$c]];
}
$bestCase = ClusterScorer::score(ClusterScorer::components($ids, array_merge($edges, $review)), $truth);
$reviewBand = [
    'review_pairs' => count($review), 'review_truly_same' => $reviewSame,
    'review_share_of_true_pairs_pct' => round(100 * $reviewSame / max(1, (int) $metrics['true_pairs']), 2),
    'f1_if_review_all_different' => $metrics['pairwise_f1'], 'f1_if_review_all_same' => $bestCase['pairwise_f1'],
];

// the sweep of the match threshold over the stored edges (an oracle view: components of the edges at or above t, without the cluster-size guards)
$big = (int) $pdo->query('SELECT count(*) FROM rb_data')->fetchColumn() > 300000; // the sweep and the key completeness hold every pair in PHP memory
$sweep = [];
$stored = isset($options['skip-sweep']) || $big ? [] : $connection->fetchAll(sprintf("SELECT a, b, probability FROM %s WHERE verdict <> 'v'", $names->linkageDedupe('bench', 'pairs')));
foreach ($stored === [] ? [] : [0.5, 0.7, 0.8, 0.9, 0.95, 0.99] as $t) {
    $e = [];
    foreach ($stored as $row) {
        if (Coerce::float($row['probability']) >= $t) {
            $e[] = [Coerce::int($row['a']), Coerce::int($row['b'])];
        }
    }
    $s = ClusterScorer::score(ClusterScorer::components($ids, $e), $truth);
    $sweep[(string) $t] = ['precision' => $s['pairwise_precision'], 'recall' => $s['pairwise_recall'], 'f1' => $s['pairwise_f1']];
}
unset($stored);

// blocking: pairs completeness (true pairs that share a blocking key) and reduction ratio
$candidates = Coerce::int($stats['candidates'] ?? 0);
[$select, $columns, $alt] = (new Blocking($fuzzphony->definition('rb_data'), $names, $definition, PackLoader::load($definition->locales)))->select($definition->fields());
$keys = new BlockKeys($definition, PackLoader::load($definition->locales));
$blocks = [];
$text = static fn(mixed $v): ?string => $v === null || trim(Coerce::str($v)) === '' ? null : trim(Coerce::str($v));
foreach (isset($options['skip-pc']) || $big ? [] : $connection->fetchAll(sprintf('SELECT %s FROM %s s', $select, $names->sidecar($fuzzphony->definition('rb_data')))) as $row) {
    $id = Coerce::int($row['k']);
    foreach ($keys->of(array_map(static fn(string $c): ?string => $text($row[$c]), $columns), array_map(static fn(string $c): ?string => $text($row[$c]), $alt)) as [$kind, $key, $sub]) {
        $blocks[$kind . '|' . $key][$sub][] = $id;
    }
}
$covered = [];
foreach ($blocks as $block) {
    $all = array_merge(...array_values($block));
    $groups = count($all) <= $dedupe['block_cap'] ? [$all] : array_filter($block, static fn(array $g, int|string $sub): bool => $sub !== '' && count($g) <= $dedupe['block_cap'], \ARRAY_FILTER_USE_BOTH);
    foreach ($groups as $group) {
        $byEntity = [];
        foreach ($group as $id) {
            $byEntity[$truth[$id]][] = $id;
        }
        foreach ($byEntity as $same) {
            sort($same);
            for ($i = 0, $c = count($same); $i < $c; ++$i) {
                for ($j = $i + 1; $j < $c; ++$j) {
                    $covered[$same[$i] . ':' . $same[$j]] = true;
                }
            }
        }
    }
}
unset($blocks);
$allPairs = $n * ($n - 1) / 2;
$blocking = [
    'candidate_pairs' => $candidates, 'pairs_completeness_pct' => isset($options['skip-pc']) || $big ? null : round(100 * count($covered) / max(1, (int) $metrics['true_pairs']), 2),
    'reduction_ratio_pct' => round(100 * (1 - $candidates / max(1.0, $allPairs)), 4), 'true_pairs_in_keys' => count($covered),
    'giant_blocks' => Coerce::int($stats['giant_blocks'] ?? 0), 'giant_blocks_skipped' => Coerce::int($stats['giant_blocks_skipped'] ?? 0),
];

$git = trim((string) shell_exec('git -C ' . escapeshellarg(__DIR__) . ' rev-parse --short HEAD 2>&1'));
$pg = (string) $pdo->query('SHOW server_version')->fetchColumn();
$report = [
    'dataset' => $dataset, 'title' => $map['title'], 'rows' => $n, 'seed' => $seed, 'archive_sha256' => $sha, 'attribution' => $map['attribution'],
    'truth' => $map['truth'], 'nature' => $map['synthetic'], 'training' => 'unsupervised EM, no label read',
    'config_hash' => substr(sha1(json_encode([$config, $spec], \JSON_THROW_ON_ERROR)), 0, 12),
    'metrics' => ['clusters' => $metrics, 'review_band' => $reviewBand, 'threshold_sweep_oracle' => $sweep, 'blocking' => $blocking, 'pairs' => ['stored' => Coerce::int($stats['pairs_stored'] ?? 0), 'edges' => Coerce::int($stats['edges'] ?? 0), 'vetoes' => Coerce::int($stats['vetoes'] ?? 0), 'guard_cuts' => Coerce::int($stats['guard_cuts'] ?? 0)]],
    'timings' => $timings + ['phase_seconds' => $stats['seconds'] ?? null, 'rows_per_s_total' => round($n / max(0.1, ($timings['index_s'] ?? 0) + $timings['train_s'] + $timings['dedupe_s']), 1)],
    'environment' => ['git' => $git, 'php' => \PHP_VERSION, 'postgres' => $pg, 'shared_buffers' => (string) $pdo->query('SHOW shared_buffers')->fetchColumn(), 'workers' => $workers, 'php_peak_mb' => round(memory_get_peak_usage(true) / 1048576), 'os' => \PHP_OS_FAMILY],
];
if (!is_dir($out)) {
    mkdir($out, 0777, true);
}
$base = sprintf('%s/%s-%d-%d', $out, $dataset, $n, $seed);
file_put_contents($base . '.json', json_encode($report, \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR) . "\n");
$c = $metrics;
$md = sprintf(
    "### %s, %d rows, seed %d\n\nTruth: %s. Nature: %s. Training: unsupervised EM, no label read. Match %.2f, review %.2f.\n\n"
    . "| metric | value |\n|---|---|\n| pairwise precision / recall / F1 | %.2f / %.2f / **%.2f** |\n| B-cubed P / R / F1 | %.2f / %.2f / %.2f |\n| purity / inverse purity | %.2f / %.2f |\n"
    . "| predicted / true clusters | %d / %d |\n| over-merged clusters, largest cluster | %d, %d |\n| pairs completeness / reduction ratio | %.2f %% / %.4f %% |\n"
    . "| review pairs (truly same), share of true pairs | %d (%d), %.2f %% |\n| F1 if review = all different / all same | %.2f / %.2f |\n| time: index / train / dedupe | %s s / %s s / %s s (%d worker(s)) |\n\n%s\n",
    $map['title'],
    $n,
    $seed,
    $map['truth'],
    $map['synthetic'],
    $thresholds['match'],
    $thresholds['review'],
    $c['pairwise_precision'],
    $c['pairwise_recall'],
    $c['pairwise_f1'],
    $c['bcubed_precision'],
    $c['bcubed_recall'],
    $c['bcubed_f1'],
    $c['purity'],
    $c['inverse_purity'],
    $c['predicted_clusters'],
    $c['true_clusters'],
    $c['over_merged_clusters'],
    $c['largest_cluster'],
    $blocking['pairs_completeness_pct'],
    $blocking['reduction_ratio_pct'],
    $reviewBand['review_pairs'],
    $reviewBand['review_truly_same'],
    $reviewBand['review_share_of_true_pairs_pct'],
    $reviewBand['f1_if_review_all_different'],
    $reviewBand['f1_if_review_all_same'],
    $timings['index_s'],
    $timings['train_s'],
    $timings['dedupe_s'],
    $workers,
    'Credit: ' . $map['attribution'],
);
file_put_contents($base . '.md', $md);
echo $md;
echo "written: $base.json\n";

// the committed aggregate numbers (spec D9): --update-baseline records this run, --check compares it (tolerance in percentage points)
$baselineFile = __DIR__ . '/baseline.json';
$all = is_file($baselineFile) ? json_decode((string) file_get_contents($baselineFile), true, 512, \JSON_THROW_ON_ERROR) : ['tolerance' => 0.5, 'runs' => []];
$runKey = Baseline::key($dataset, $n, $seed);
if (isset($options['update-baseline'])) {
    $all['runs'][$runKey] = Baseline::entry($metrics) + ['profile_hash' => $report['config_hash']];
    ksort($all['runs']);
    file_put_contents($baselineFile, json_encode($all, \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR) . "\n");
    echo "baseline updated: $runKey\n";
}
if (isset($options['check'])) {
    if (!isset($all['runs'][$runKey])) {
        fwrite(\STDERR, "no baseline for $runKey\n");
        exit(2);
    }
    $diff = Baseline::compare($metrics, $all['runs'][$runKey], (float) ($all['tolerance'] ?? 0.5));
    echo $diff === [] ? "baseline check: OK ($runKey)\n" : "baseline check FAILED:\n  " . implode("\n  ", $diff) . "\n";
    exit($diff === [] ? 0 : 1);
}
