<?php

declare(strict_types=1);

/*
 * Training on the generator's tables, and what it buys: precision and recall of the lookup at the verdict thresholds, with the
 * comparators' priors only vs the trained weights (spec section 8: "the gain must be visible, otherwise EM is not worth its code").
 *
 *   php tools/linkage/train-bench.php [--setup] [--probes=2000] [--sample=20000] [--random-pairs=200000] [--seed=42] [--profile=person] [--dump=<prefix>] [--trigram]
 *   (env FUZZPHONY_LINKAGE_DSN; the tables come from generate.sql)
 *
 * Probes are rows drawn deterministically (md5 order) among ALL rows (singletons too, so a false match on a probe without a duplicate
 * counts). A predicted pair = a candidate (not the probe itself) with P >= threshold; a true pair = same entity_id. Recall is over all
 * true pairs of the probes (also those the blocking misses). entity_id is only read here, never by the training.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;

$options = getopt('', ['setup', 'probes:', 'sample:', 'random-pairs:', 'seed:', 'profile:', 'dump:', 'trigram']);
$int = static fn(string $name, int $default): int => isset($options[$name]) && is_string($options[$name]) ? (int) $options[$name] : $default;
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
$profiles = [
    'person' => [
        'index' => 'lk_people', 'locales' => ['hu', 'en'],
        'compare' => [
            // no own birth_name comparator: for everyone not married it is a copy of the name, and two comparators of the same value
            // break the conditional independence Fellegi-Sunter assumes (an exact name would count twice); alsoAgainst uses it
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
            'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'trigram_index' => isset($options['trigram']),
    ],
    'company' => [
        'index' => 'lk_companies', 'locales' => ['hu', 'en'],
        'compare' => ['name' => 'company_name', 'tax_number' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_number'], 'reg_number' => ['comparator' => 'identifier', 'scheme' => 'hu.company_reg'], 'city' => 'place'],
        'block' => ['tax_number', 'reg_number', 'name'],
        'trigram_index' => isset($options['trigram']),
    ],
];
$sets = [
    'person' => ['lk_person', ['name', 'mother_name', 'birth_date', 'birth_place', 'tax_id']],
    'company' => ['lk_company', ['name', 'tax_number', 'reg_number', 'city']],
];
$definitions = array_values(array_map(static fn(string $name, array $config): ProfileDefinition => ProfileLoader::fromArray($name, $config), array_keys($profiles), $profiles));
// the engine knows the trigram indexes the profiles ask for (the bundle wires the same when linkage is configured)
$fuzzphony = new Fuzzphony(new PostgresEngine($connection, indexRequirements: new LinkageIndexes(static fn(): array => $definitions)), new IndexRegistry([$people, $companies]));
if (isset($options['setup'])) {
    $started = microtime(true);
    $fuzzphony->schema()->apply($connection);
    $fuzzphony->reindex('lk_people');
    $fuzzphony->reindex('lk_companies');
    printf("setup (schema + reindex of both): %.1f s\n", microtime(true) - $started);
}

$only = isset($options['profile']) && is_string($options['profile']) ? $options['profile'] : null;
$registry = new ProfileRegistry($fuzzphony->registry());
foreach ($definitions as $definition) {
    $registry->register($definition, 'train-bench');
}
$trainer = new Trainer($fuzzphony, $connection, $registry);
$train = new TrainOptions(sample: $int('sample', 20000), randomPairs: $int('random-pairs', 200000), seed: $int('seed', 42));
$thresholds = [0.5, 0.8, 0.9, 0.95, 0.99];

foreach ($sets as $profile => [$table, $columns]) {
    if ($only !== null && $only !== $profile) {
        continue;
    }
    $definition = $registry->get($profile);
    $started = microtime(true);
    $result = $trainer->train($profile, null, $train);
    if (isset($options['dump']) && is_string($options['dump'])) {
        // the whole model at full precision: a change to the training (or the comparators) that must not move the weights diffs empty
        file_put_contents($options['dump'] . '.' . $profile . '.json', json_encode(['lambda' => $result->model->lambda, 'params' => $result->model->params, 'freq' => $result->model->freq, 'stats' => $result->stats], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_PRETTY_PRINT));
    }
    printf("%s: trained in %.1f s (sample %d, union pairs %d, lambda %.4f, converged %s, fallbacks %s, capped %s)\n", $profile, microtime(true) - $started, Coerce::int($result->stats['sample']), Coerce::int($result->stats['union_pairs']), $result->model->lambda, json_encode($result->stats['converged']), json_encode($result->stats['fallbacks']), json_encode($result->stats['capped']));
    foreach ($result->model->params as $field => $levels) {
        printf("  %-12s %s\n", $field, implode('  ', array_map(static fn(string $l, array $mu): string => sprintf('%s %.3f/%.5f', $l, $mu[0], $mu[1]), array_keys($levels), $levels)));
    }
    printf("  frequent values: %s\n", json_encode($result->stats['frequent_values']));

    $models = [
        'priors' => Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales))),
        'trained' => $result->model,
    ];
    $rows = $connection->fetchAll(sprintf(
        'SELECT t.id, %1$s, (SELECT count(*) FROM %2$s o WHERE o.entity_id = t.entity_id AND o.id <> t.id) AS others, t.entity_id FROM %2$s t ORDER BY md5(t.id::text) LIMIT %3$d',
        implode(', ', array_map(static fn(string $c): string => 't.' . $c . ($c === 'birth_date' ? '::text' : ''), $columns)),
        $table,
        $int('probes', 2000),
    ));
    $entity = [];
    foreach ($connection->fetchAll(sprintf('SELECT id, entity_id FROM %s', $table)) as $r) {
        $entity[Coerce::int($r['id'])] = Coerce::int($r['entity_id']);
    }
    $truth = [];
    $truePairs = array_sum(array_map(static fn(array $r): int => Coerce::int($r['others']), $rows));
    foreach ($models as $label => $model) {
        $weights = (new InMemoryWeights())->set($profile, null, new Weights(1, $model));
        $linker = Linker::postgres($fuzzphony, [$profile => $profiles[$profile]], $weights);
        $query = $linker->profile($profile)->unlogged()->includeNonMatches()->limit(100);
        $predicted = array_fill_keys(array_map('strval', $thresholds), 0);
        $correct = $predicted;
        foreach ($rows as $row) {
            $probe = [];
            foreach ($columns as $c) {
                $probe[$c] = is_string($row[$c]) ? $row[$c] : null;
            }
            foreach ($query->match($probe)->candidates as $c) {
                if ((int) $c->id === Coerce::int($row['id'])) {
                    continue;
                }
                $same = $entity[(int) $c->id] === Coerce::int($row['entity_id']);
                if ($same && $label === 'trained') {
                    foreach ($c->fields as $f) {
                        $truth[$f->name][$f->level] = ($truth[$f->name][$f->level] ?? 0) + 1;
                    }
                }
                foreach ($thresholds as $t) {
                    if ($c->probability >= $t) {
                        ++$predicted[(string) $t];
                        $correct[(string) $t] += $same ? 1 : 0;
                    }
                }
            }
        }
        printf("  %-8s", $label);
        foreach ($thresholds as $t) {
            printf(' | P>=%.2f prec %5.1f%% rec %5.1f%%', $t, 100 * $correct[(string) $t] / max(1, $predicted[(string) $t]), 100 * $correct[(string) $t] / max(1, $truePairs));
        }
        printf("\n");
    }
    printf("  m among the true pairs found (entity_id, measurement only) / trained m:
");
    foreach ($truth as $field => $levels) {
        unset($levels['missing']);
        $total = max(1, array_sum($levels));
        printf("  %-12s %s
", $field, implode('  ', array_map(static fn(string $l, array $mu): string => sprintf('%s %.3f/%.3f', $l, ($levels[$l] ?? 0) / $total, $mu[0]), array_keys($result->model->params[$field]), $result->model->params[$field])));
    }
}
