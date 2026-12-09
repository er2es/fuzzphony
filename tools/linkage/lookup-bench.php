<?php

declare(strict_types=1);

/*
 * A first recall and latency measurement of the linkage lookup on the generator's tables (the full benchmark comes with phase 5).
 *
 *   php tools/linkage/lookup-bench.php [--setup] [--probes=2000] [--explain] [--trigram] [--frequent=200]      (env FUZZPHONY_LINKAGE_DSN)
 *
 * --apply runs the schema apply only (builds or drops the per-field GINs on filled sidecars, no reindex).
 * --trigram turns on trigram_index in both profiles (with --setup the apply builds the per-field GINs; --setup without it drops them).
 * --profile=person|company runs one profile only.
 * --explain-name=<name> explains the lookup of the first row with that name (with --explain) instead of the first probe.
 * --dump=<file> writes every result (candidates, scores, order, explanations; no timing) as JSON lines: a before/after diff of a change
 *   to the comparators or the scoring must be empty.
 * --frequent adds that many probes taken from the most frequent names (the slow tail of the name pass).
 * The latency is split: SQL = the blocking statement round trip, PHP = parsing the probe, comparing and scoring the candidates.
 *
 * --setup creates the two indexes (lk_people over lk_person, lk_companies over lk_company) and reindexes them. Weights are the
 * comparators' priors (training arrives with phase 4), so the verdict numbers are untrained; the candidate recall does not depend on them.
 * Candidate recall = the share of true pairs (probe row, another row of its entity) found among the scored candidates (limit 100,
 * non-matches included). Probes are drawn deterministically (md5 order) among rows whose entity has at least two rows.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Scoring\Verdict;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;

$options = getopt('', ['setup', 'probes:', 'explain', 'trigram', 'frequent:', 'apply', 'dump:', 'explain-name:', 'profile:', 'variant:']);
$env = getenv('FUZZPHONY_LINKAGE_DSN');
$dsn = is_string($env) && $env !== '' ? $env : 'pgsql:host=127.0.0.1;port=55437;dbname=fz_test;user=postgres;password=pw';
$pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$connection = new class (new PdoConnection($pdo)) implements Connection {
    public float $ms = 0.0;

    public function __construct(private readonly Connection $inner) {}

    #[\Override]
    public function fetchAll(string $sql, array $params = []): array
    {
        $started = hrtime(true);
        try {
            return $this->inner->fetchAll($sql, $params);
        } finally {
            $this->ms += (hrtime(true) - $started) / 1e6;
        }
    }

    #[\Override]
    public function fetchValue(string $sql, array $params = []): mixed
    {
        return $this->inner->fetchValue($sql, $params);
    }

    #[\Override]
    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($sql, $params);
    }

    #[\Override]
    public function transactional(callable $callback): mixed
    {
        // the whole transaction counts as SQL (BEGIN, the pg_trgm setting, the statement, COMMIT: round trips); what ran inside is in it
        $before = $this->ms;
        $started = hrtime(true);
        try {
            return $this->inner->transactional(fn(): mixed => $callback($this));
        } finally {
            $this->ms = $before + (hrtime(true) - $started) / 1e6;
        }
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }
};
$frequent = isset($options['frequent']) && is_string($options['frequent']) ? (int) $options['frequent'] : 0;
$trigram = isset($options['trigram']);
$dump = isset($options['dump']) && is_string($options['dump']) ? fopen($options['dump'], 'w') : null;
$probes = isset($options['probes']) && is_string($options['probes']) ? (int) $options['probes'] : 2000;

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
            'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
            'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
        ],
        'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        'trigram_index' => $trigram,
    ],
    'company' => [
        'index' => 'lk_companies', 'locales' => ['hu', 'en'],
        'compare' => ['name' => 'company_name', 'tax_number' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_number'], 'reg_number' => ['comparator' => 'identifier', 'scheme' => 'hu.company_reg'], 'city' => 'place'],
        'block' => ['tax_number', 'reg_number', 'name'],
        'trigram_index' => $trigram,
    ],
];
// --variant=rules: the birth_date + mother_name pass and the scoring rules of hardcases-bench.php (the README's 'after' numbers)
if (($options['variant'] ?? null) === 'rules') {
    $profiles['person']['block'] = ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], ['key' => 'birth_date', 'swapped' => true, 'with' => 'mother_name'], 'name'];
    $profiles['person']['rules'] = require __DIR__ . '/rules-person.php';
    $profiles['company']['rules'] = require __DIR__ . '/rules-company.php';
}
$definitions = array_values(array_map(static fn(string $name, array $config): ProfileDefinition => ProfileLoader::fromArray($name, $config), array_keys($profiles), $profiles));
// the engine knows the trigram indexes the profiles ask for (the bundle wires the same when linkage is configured)
$fuzzphony = new Fuzzphony(new PostgresEngine($connection, indexRequirements: new LinkageIndexes(static fn(): array => $definitions)), new IndexRegistry([$people, $companies]));
$weights = new InMemoryWeights();
$linker = Linker::postgres($fuzzphony, $definitions, $weights);
foreach ($linker->profiles() as $name => $profile) {
    $weights->set($name, null, new Weights(0, Model::fromPriors(ComparatorFactory::build($profile, PackLoader::load($profile->locales)), 0.1)));
}

if (isset($options['setup']) || isset($options['apply'])) {
    $started = microtime(true);
    $fuzzphony->schema()->apply($connection);
    if (isset($options['setup'])) {
        $fuzzphony->reindex('lk_people');
        $fuzzphony->reindex('lk_companies');
    }
    printf("%s: %.1f s\n", isset($options['setup']) ? 'setup (schema + reindex of both)' : 'schema apply', microtime(true) - $started);
    $connection->execute('ANALYZE');
}

// the probe selection joins every row to the others of its entity: without these a 1M run spends minutes there
$connection->execute('CREATE INDEX IF NOT EXISTS lk_person_entity ON lk_person (entity_id)');
$connection->execute('CREATE INDEX IF NOT EXISTS lk_company_entity ON lk_company (entity_id)');

$sets = [
    'person' => ['lk_person', ['name', 'birth_name', 'mother_name', 'birth_date', 'birth_place', 'tax_id']],
    'company' => ['lk_company', ['name', 'tax_number', 'reg_number', 'city']],
];
foreach ($sets as $profile => [$table, $columns]) {
    if (isset($options['profile']) && $options['profile'] !== $profile) {
        continue;
    }
    $total = Coerce::int($connection->fetchValue("SELECT count(*) FROM {$table}"));
    $rows = $connection->fetchAll(sprintf(
        'SELECT t.id, t.entity_id, %1$s, (SELECT array_agg(o.id ORDER BY o.id) FROM %2$s o WHERE o.entity_id = t.entity_id AND o.id <> t.id) AS others
         FROM %2$s t WHERE EXISTS (SELECT 1 FROM %2$s o WHERE o.entity_id = t.entity_id AND o.id <> t.id) ORDER BY md5(t.id::text) LIMIT %3$d',
        implode(', ', array_map(static fn(string $c): string => 't.' . $c . ($c === 'birth_date' ? '::text' : ''), $columns)),
        $table,
        $probes + 200,
    ));
    $query = $linker->profile($profile)->unlogged()->includeNonMatches()->limit(100);
    /** @param list<array<string, mixed>> $rows */
    $run = static function (array $rows, int $warmup) use ($query, $columns, $connection, $dump): array {
        $stats = ['times' => [], 'sql' => [], 'php' => [], 'pairs' => 0, 'found' => 0, 'any' => 0, 'matched' => 0, 'true' => 0, 'scored' => 0, 'capped' => 0, 'slow' => []];
        foreach ($rows as $n => $row) {
            assert(is_array($row));
            $probe = [];
            foreach ($columns as $c) {
                $probe[$c] = is_string($row[$c]) ? $row[$c] : null;
            }
            $connection->ms = 0.0;
            $started = hrtime(true);
            $result = $query->match($probe);
            $ms = (hrtime(true) - $started) / 1e6;
            if ($dump !== null && $dump !== false) {
                $array = $result->toArray();
                unset($array['took_ms']);
                fwrite($dump, json_encode($array, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION) . "\n");
            }
            if ($n < $warmup) {
                continue;
            }
            $stats['times'][] = $ms;
            $stats['sql'][] = $connection->ms;
            $stats['php'][] = $ms - $connection->ms;
            $stats['slow'][] = [$ms, Coerce::str($row['name'] ?? ''), $connection->ms, $result->candidatesScored];
            $others = $row['others'] === null ? [] : array_map(intval(...), explode(',', trim(Coerce::str($row['others']), '{}')));
            $ids = array_map(static fn($c): int => (int) $c->id, $result->candidates);
            $hits = count(array_intersect($others, $ids));
            $stats['pairs'] += count($others);
            $stats['found'] += $hits;
            $stats['any'] += $hits > 0 || $others === [] ? 1 : 0;
            $stats['scored'] += $result->candidatesScored;
            $stats['capped'] += $result->capped !== [] ? 1 : 0;
            foreach ($result->candidates as $c) {
                if ($c->verdict !== Verdict::NonMatch && (int) $c->id !== Coerce::int($row['id'])) {
                    ++$stats['matched'];
                    $stats['true'] += in_array((int) $c->id, $others, true) ? 1 : 0;
                }
            }
        }
        foreach (['times', 'sql', 'php'] as $k) {
            sort($stats[$k]);
        }
        rsort($stats['slow']);

        return $stats;
    };
    $pct = static function (array $times, float $p): float {
        $value = $times[max(0, (int) ceil($p * count($times)) - 1)];

        return is_float($value) ? $value : 0.0;
    };
    $s = $run($rows, 200);
    $measured = count($s['times']);
    printf(
        "%-8s rows %d, probes %d: candidate recall (pairs) %.2f%%, probes with >= 1 true match %.2f%%, avg scored %.1f, capped %.1f%%\n"
        . "         latency ms p50 %.2f  p95 %.2f  p99 %.2f  max %.2f | SQL p50 %.2f p95 %.2f | PHP p50 %.2f p95 %.2f (%.2f ms per 600 candidates)\n"
        . "         untrained verdicts: match+review precision %.2f%%, recall %.2f%% | slowest: %s\n",
        $profile,
        $total,
        $measured,
        100 * $s['found'] / max(1, $s['pairs']),
        100 * $s['any'] / max(1, $measured),
        $s['scored'] / max(1, $measured),
        100 * $s['capped'] / max(1, $measured),
        $pct($s['times'], 0.5),
        $pct($s['times'], 0.95),
        $pct($s['times'], 0.99),
        $s['times'][$measured - 1],
        $pct($s['sql'], 0.5),
        $pct($s['sql'], 0.95),
        $pct($s['php'], 0.5),
        $pct($s['php'], 0.95),
        600 * array_sum($s['php']) / max(1, $s['scored']),
        100 * $s['true'] / max(1, $s['matched']),
        100 * $s['true'] / max(1, $s['pairs']),
        implode(', ', array_map(static fn(array $x): string => sprintf('%s %.0f ms (SQL %.0f, %d scored)', $x[1], $x[0], $x[2], $x[3]), array_slice($s['slow'], 0, 3))),
    );
    if ($frequent > 0) {
        // one row of each of the most frequent names (the name pass's worst case), warm: the first 20 again
        $hot = $connection->fetchAll(sprintf(
            'SELECT DISTINCT ON (t.name) t.id, %1$s, (SELECT array_agg(o.id ORDER BY o.id) FROM %2$s o WHERE o.entity_id = t.entity_id AND o.id <> t.id) AS others
             FROM %2$s t WHERE t.name IN (SELECT name FROM %2$s GROUP BY name ORDER BY count(*) DESC, name LIMIT %3$d) ORDER BY t.name, md5(t.id::text)',
            implode(', ', array_map(static fn(string $c): string => 't.' . $c . ($c === 'birth_date' ? '::text' : ''), $columns)),
            $table,
            $frequent,
        ));
        $f = $run([...array_slice($hot, 0, 20), ...$hot], 20);
        $m = count($f['times']);
        printf(
            "         frequent names (%d): latency p50 %.2f p95 %.2f p99 %.2f max %.2f | SQL p95 %.2f | avg scored %.1f, capped %.1f%%, recall %.2f%% | slowest: %s\n",
            $m,
            $pct($f['times'], 0.5),
            $pct($f['times'], 0.95),
            $pct($f['times'], 0.99),
            $f['times'][$m - 1],
            $pct($f['sql'], 0.95),
            $f['scored'] / max(1, $m),
            100 * $f['capped'] / max(1, $m),
            100 * $f['found'] / max(1, $f['pairs']),
            implode(', ', array_map(static fn(array $x): string => sprintf('%s %.0f ms', $x[1], $x[0]), array_slice($f['slow'], 0, 3))),
        );
    }
    if (isset($options['explain'])) {
        $definition = $linker->profiles()[$profile];
        $index = $fuzzphony->definition($definition->index);
        $engine = $fuzzphony->engine();
        assert($engine instanceof PostgresEngine);
        $pack = PackLoader::load($definition->locales);
        $sample = $rows[0];
        if (isset($options['explain-name']) && is_string($options['explain-name'])) {
            $sample = $connection->fetchAll(sprintf('SELECT %s FROM %s t WHERE t.name = :n LIMIT 1', implode(', ', array_map(static fn(string $c): string => 't.' . $c . ($c === 'birth_date' ? '::text' : ''), $columns)), $table), ['n' => $options['explain-name']])[0] ?? $sample;
        }
        $input = [];
        foreach (array_intersect($columns, $definition->fields()) as $c) {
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
