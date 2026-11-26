<?php

declare(strict_types=1);

/*
 * A first recall and latency measurement of the linkage lookup on the generator's tables (the full benchmark comes with phase 5).
 *
 *   php tools/linkage/lookup-bench.php [--setup] [--probes=2000] [--explain]      (env FUZZPHONY_LINKAGE_DSN)
 *
 * --setup creates the two indexes (lk_people over lk_person, lk_companies over lk_company) and reindexes them. Weights are the
 * comparators' priors (training arrives with phase 4), so the verdict numbers are untrained; the candidate recall does not depend on them.
 * Candidate recall = the share of true pairs (probe row, another row of its entity) found among the scored candidates (limit 100,
 * non-matches included). Probes are drawn deterministically (md5 order) among rows whose entity has at least two rows.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;

$options = getopt('', ['setup', 'probes:', 'explain']);
$env = getenv('FUZZPHONY_LINKAGE_DSN');
$dsn = is_string($env) && $env !== '' ? $env : 'pgsql:host=127.0.0.1;port=55437;dbname=fz_test;user=postgres;password=pw';
$pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$connection = new PdoConnection($pdo);
$probes = isset($options['probes']) && is_string($options['probes']) ? (int) $options['probes'] : 2000;

$people = IndexDefinition::builder('lk_people')
    ->fromQuery("SELECT id, name, birth_name, mother_name, birth_place, birth_date, regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id FROM lk_person")
    ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
    ->filter('birth_date', 'date')->filter('tax_id', 'string')->language('simple')->sync('manual')->build();
$companies = IndexDefinition::builder('lk_companies')
    ->fromQuery("SELECT id, name, city, regexp_replace(coalesce(tax_number, ''), '[^0-9]', '', 'g') AS tax_number, upper(regexp_replace(coalesce(reg_number, ''), '[^0-9A-Za-z]', '', 'g')) AS reg_number FROM lk_company")
    ->field('name', 'A', fuzzy: true)->field('city', 'C', fuzzy: true)
    ->filter('tax_number', 'string')->filter('reg_number', 'string')->language('simple')->sync('manual')->build();
$fuzzphony = Fuzzphony::postgres($connection, [$people, $companies]);
if (isset($options['setup'])) {
    $started = microtime(true);
    $fuzzphony->schema()->apply($connection);
    $fuzzphony->reindex('lk_people');
    $fuzzphony->reindex('lk_companies');
    printf("setup (schema + reindex of both): %.1f s\n", microtime(true) - $started);
}

$profiles = [
    'person' => [
        'index' => 'lk_people', 'locales' => ['hu', 'en'],
        'compare' => [
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'birth_name' => 'person_name', 'mother_name' => 'person_name',
            'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
    ],
    'company' => [
        'index' => 'lk_companies', 'locales' => ['hu', 'en'],
        'compare' => ['name' => 'company_name', 'tax_number' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_number'], 'reg_number' => ['comparator' => 'identifier', 'scheme' => 'hu.company_reg'], 'city' => 'place'],
        'block' => ['tax_number', 'reg_number', 'name'],
    ],
];
$weights = new InMemoryWeights();
$linker = Linker::postgres($fuzzphony, $profiles, $weights);
foreach ($linker->profiles() as $name => $profile) {
    $weights->set($name, null, new Weights(0, Model::fromPriors(ComparatorFactory::build($profile, PackLoader::load($profile->locales)), 0.1)));
}

$sets = [
    'person' => ['lk_person', ['name', 'birth_name', 'mother_name', 'birth_date', 'birth_place', 'tax_id']],
    'company' => ['lk_company', ['name', 'tax_number', 'reg_number', 'city']],
];
foreach ($sets as $profile => [$table, $columns]) {
    $total = Coerce::int($connection->fetchValue("SELECT count(*) FROM {$table}"));
    $rows = $connection->fetchAll(sprintf(
        'SELECT t.id, t.entity_id, %1$s, (SELECT array_agg(o.id ORDER BY o.id) FROM %2$s o WHERE o.entity_id = t.entity_id AND o.id <> t.id) AS others
         FROM %2$s t WHERE EXISTS (SELECT 1 FROM %2$s o WHERE o.entity_id = t.entity_id AND o.id <> t.id) ORDER BY md5(t.id::text) LIMIT %3$d',
        implode(', ', array_map(static fn(string $c): string => 't.' . $c . ($c === 'birth_date' ? '::text' : ''), $columns)),
        $table,
        $probes + 200,
    ));
    $query = $linker->profile($profile)->unlogged()->includeNonMatches()->limit(100);
    $times = [];
    $pairs = $found = $anyHit = $matched = $matchedTrue = $scored = $capped = 0;
    foreach ($rows as $n => $row) {
        $probe = [];
        foreach ($columns as $c) {
            $probe[$c] = is_string($row[$c]) ? $row[$c] : null;
        }
        $started = hrtime(true);
        $result = $query->match($probe);
        $ms = (hrtime(true) - $started) / 1e6;
        if ($n < 200) {
            continue; // warm-up
        }
        $times[] = $ms;
        $others = array_map(intval(...), explode(',', trim(Coerce::str($row['others']), '{}')));
        $ids = array_map(static fn($c): int => (int) $c->id, $result->candidates);
        $hits = count(array_intersect($others, $ids));
        $pairs += count($others);
        $found += $hits;
        $anyHit += $hits > 0 ? 1 : 0;
        $scored += $result->candidatesScored;
        $capped += $result->capped !== [] ? 1 : 0;
        foreach ($result->candidates as $c) {
            if ($c->verdict !== Verdict::NonMatch && (int) $c->id !== Coerce::int($row['id'])) {
                ++$matched;
                $matchedTrue += in_array((int) $c->id, $others, true) ? 1 : 0;
            }
        }
    }
    sort($times);
    $pct = static fn(float $p): float => $times[max(0, (int) ceil($p * count($times)) - 1)];
    $measured = count($times);
    printf(
        "%-8s rows %d, probes %d: candidate recall (pairs) %.2f%%, probes with >= 1 true match %.2f%%, avg scored %.1f, capped %.1f%%\n"
        . "         latency ms p50 %.2f  p95 %.2f  p99 %.2f  max %.2f | untrained verdicts: match+review precision %.2f%%, recall %.2f%%\n",
        $profile,
        $total,
        $measured,
        100 * $found / max(1, $pairs),
        100 * $anyHit / max(1, $measured),
        $scored / max(1, $measured),
        100 * $capped / max(1, $measured),
        $pct(0.5),
        $pct(0.95),
        $pct(0.99),
        $times[$measured - 1],
        100 * $matchedTrue / max(1, $matched),
        100 * $matchedTrue / max(1, $pairs),
    );

    if (isset($options['explain'])) {
        $definition = $linker->profiles()[$profile];
        $index = $fuzzphony->definition($definition->index);
        $engine = $fuzzphony->engine();
        assert($engine instanceof PostgresEngine);
        $pack = PackLoader::load($definition->locales);
        $sample = $rows[0];
        $input = [];
        foreach ($columns as $c) {
            $input[$c] = is_string($sample[$c]) ? $sample[$c] : null;
        }
        $statement = (new Blocking($index, $engine->names(), $definition, $pack))->statement(Probe::of($definition, $definition->fields(), $pack, $input), $definition->fields(), null, null, $definition->candidates);
        assert($statement !== null);
        $pdo->beginTransaction();
        $pdo->query("SELECT set_config('pg_trgm.word_similarity_threshold', '0.5', true)");
        $stmt = $pdo->prepare('EXPLAIN (ANALYZE, BUFFERS) ' . $statement['sql']);
        $stmt->execute($statement['params']);
        $plan = array_map(static fn(mixed $r): string => is_array($r) ? Coerce::str(reset($r)) : '', $stmt->fetchAll(PDO::FETCH_ASSOC));
        $pdo->rollBack();
        printf("EXPLAIN %s (passes: %s):\n  %s\n", $profile, implode(', ', $statement['passes']), implode("\n  ", $plan));
        printf("Seq Scan on the sidecar: %s\n\n", preg_grep('/Seq Scan on fuzzphony_/', $plan) === [] ? 'none' : 'YES');
    }
}
