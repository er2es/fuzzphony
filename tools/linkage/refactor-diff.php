<?php

declare(strict_types=1);

/*
 * Differential harness for the record-linkage refactor: records the lookup, dedupe (clean, mutated second run, crash + resume),
 * review/cluster/subject and evaluate output on the generator's tables. Run it on a database that is a copy of one prepared with
 * --phase=setup, once BEFORE and once AFTER a change, then `diff -r before after` must be empty.
 *
 *   php tools/linkage/refactor-diff.php --phase=setup  --dsn=<pgsql dsn> --out=<dir>     (schema, reindex, trains, writes <dir>/weights-*.json)
 *   php tools/linkage/refactor-diff.php --phase=all|lookup|dedupe|evaluate --dsn=<pgsql dsn> --out=<dir> --weights=<dir> [--workers=N]
 *
 * --workers=N runs every dedupe with the score phase in N child processes of this script (phase score-part); the output must be identical.
 *
 * Weights are loaded from files, so a scoring diff is never hidden by training. entity_id is read only to build the truth file.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Dedupe\ScorePartition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Lookup\LinkageIndexes;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

ini_set('memory_limit', '2G');
ini_set('serialize_precision', '-1');
$o = getopt('', ['phase:', 'dsn:', 'out:', 'weights:', 'workers:', 'profile:', 'part:']);
$workers = max(1, (int) ($o['workers'] ?? 1));
$phase = (string) ($o['phase'] ?? 'all');
$out = rtrim((string) ($o['out'] ?? ''), '/\\');
$weightsDir = rtrim((string) ($o['weights'] ?? $out), '/\\');
$connection = new PdoConnection(new PDO((string) ($o['dsn'] ?? ''), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
@mkdir($out, 0777, true);

$people = IndexDefinition::builder('lk_people')
    ->fromQuery("SELECT id, name, birth_name, mother_name, birth_place, birth_date, regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id FROM lk_person")
    ->field('name', 'A', fuzzy: true)->field('birth_name', 'B', fuzzy: true)->field('mother_name', 'C', fuzzy: true)->field('birth_place', 'C', fuzzy: true)
    ->filter('birth_date', 'date')->filter('tax_id', 'string')->language('simple')->sync('manual')->build();
$companies = IndexDefinition::builder('lk_companies')
    ->fromQuery("SELECT id, name, city, regexp_replace(coalesce(tax_number, ''), '[^0-9]', '', 'g') AS tax_number, upper(regexp_replace(coalesce(reg_number, ''), '[^0-9A-Za-z]', '', 'g')) AS reg_number FROM lk_company")
    ->field('name', 'A', fuzzy: true)->field('city', 'C', fuzzy: true)
    ->filter('tax_number', 'string')->filter('reg_number', 'string')->language('simple')->sync('manual')->build();
$dedupe = ['max_cluster_size' => 50, 'veto' => 0.5, 'block_cap' => 500];
$th = ['match' => 0.95, 'review' => 0.5];
$person = [
    'index' => 'lk_people', 'locales' => ['hu', 'en'],
    'compare' => [
        'name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'mother_name' => 'person_name',
        'birth_date' => 'date', 'birth_place' => 'place', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id'],
    ],
    'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
    'thresholds' => $th, 'dedupe' => $dedupe,
];
$company = [
    'index' => 'lk_companies', 'locales' => ['hu', 'en'],
    'compare' => ['name' => 'company_name', 'tax_number' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_number'], 'reg_number' => ['comparator' => 'identifier', 'scheme' => 'hu.company_reg'], 'city' => 'place'],
    'block' => ['tax_number', 'reg_number', 'name'], 'thresholds' => $th, 'dedupe' => $dedupe,
];
// profile => [config, weights file, source table]
$profiles = [
    'person' => [$person + ['rules' => require __DIR__ . '/rules-person.php'], 'person', 'lk_person'],
    'person_plain' => [$person, 'person', 'lk_person'],
    'person_susp' => [array_merge($person, ['dedupe' => $dedupe + ['on_change' => 'suspend', 'audit_chain' => true], 'rules' => require __DIR__ . '/rules-person.php']), 'person', 'lk_person'],
    'person_crash' => [$person, 'person', 'lk_person'],
    'company' => [$company + ['rules' => require __DIR__ . '/rules-company.php'], 'company', 'lk_company'],
];
$definitions = array_values(array_map(static fn(string $n, array $p) => ProfileLoader::fromArray($n, $p[0]), array_keys($profiles), $profiles));
$names = new Names();
$fuzzphony = new Fuzzphony(new PostgresEngine($connection, indexRequirements: new LinkageIndexes(static fn(): array => $definitions)), new IndexRegistry([$people, $companies]));
$registry = new ProfileRegistry($fuzzphony->registry());
foreach ($definitions as $d) {
    $registry->register($d, 'refactor-diff');
}
$json = static fn(mixed $v): string => json_encode($v, \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
$write = static function (string $file, array $lines) use ($out, $json): void {
    @mkdir(dirname($out . '/' . $file), 0777, true);
    file_put_contents($out . '/' . $file, implode("\n", array_map($json, $lines)) . "\n");
};

if ($phase === 'setup') {
    $fuzzphony->schema()->apply($connection);
    $fuzzphony->reindex('lk_people');
    $fuzzphony->reindex('lk_companies');
    DedupeSchema::plan($names, $registry, $fuzzphony)->apply($connection);
    foreach (['person' => 'person_plain', 'company' => 'company'] as $file => $profile) {
        $r = (new Trainer($fuzzphony, $connection, $registry))->train($profile, null, new TrainOptions(sample: 20000, randomPairs: 200000));
        file_put_contents($weightsDir . '/weights-' . $file . '.json', json_encode(WeightsStore::encode($r->model, $r->hashes), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
    }
    echo "setup done\n";
    exit(0);
}

$weights = new InMemoryWeights();
foreach ($profiles as $name => [$config, $file]) {
    $weights->set($name, null, new Weights(1, WeightsStore::decode(1, (string) file_get_contents($weightsDir . '/weights-' . $file . '.json'))->model));
}
$linker = new Linker($fuzzphony, $registry, $weights, connection: $connection, writer: $connection);
$run = new DedupeRun($fuzzphony, $connection, $registry, $weights);
if ($phase === 'score-part') { // a child of --workers
    $run->scorePart((string) $o['profile'], null, ScorePartition::parse((string) $o['part']), new DedupeOptions(batch: 4000));
    exit(0);
}
$options = static fn(int $batch, bool $restart = false, bool $resume = false, string $profile = ''): DedupeOptions => new DedupeOptions(
    $batch,
    $resume,
    $restart,
    false,
    $workers,
    $workers > 1 ? static fn(int $p, int $of): array => [\PHP_BINARY, __FILE__, '--phase=score-part', '--dsn=' . $o['dsn'], '--out=' . $o['out'], '--weights=' . $weightsDir, '--profile=' . $profile, '--part=' . ($p + 1) . '/' . $of] : null,
);
$rows = static fn(string $sql, array $p = []): array => $connection->fetchAll($sql, $p);
$strip = static function (mixed $v): mixed {
    if (is_array($v) && isset($v["stats"])) {
        unset($v["stats"]["seconds"]);
    }
    if (is_array($v)) {
        unset($v['took_ms'], $v['tookMs'], $v['seconds'], $v['statementMs']);
    }

    return $v;
};

if (in_array($phase, ['all', 'lookup'], true)) {
    $fields = ['person' => ['name', 'birth_name', 'mother_name', 'birth_place', 'birth_date', 'tax_id'], 'company' => ['name', 'city', 'tax_number', 'reg_number']];
    $lines = [];
    $explain = [];
    foreach (['person', 'person_plain', 'company'] as $profile) {
        $kind = str_starts_with($profile, 'person') ? 'person' : 'company';
        $table = $profiles[$profile][2];
        $pcols = $kind === 'person' ? "name, birth_name, mother_name, birth_place, birth_date::text AS birth_date, regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id" : "name, city, regexp_replace(coalesce(tax_number, ''), '[^0-9]', '', 'g') AS tax_number, upper(regexp_replace(coalesce(reg_number, ''), '[^0-9A-Za-z]', '', 'g')) AS reg_number";
        $probes = $rows(sprintf('(SELECT id, %1$s FROM %2$s ORDER BY md5(id::text) LIMIT 250) UNION ALL (SELECT id, %1$s FROM %2$s WHERE flags <> \'{}\' ORDER BY md5(id::text || \'x\') LIMIT 250)', $pcols, $table));
        foreach ($probes as $i => $row) {
            $probe = [];
            foreach ($fields[$kind] as $f) {
                if (is_string($row[$f] ?? null) && trim($row[$f]) !== '') {
                    $probe[$f] = $row[$f];
                }
            }
            $variants = ['sys' => [$probe, fn($q) => $q->limit(20)], 'thr' => [$probe, fn($q) => $q->thresholds(0.9, 0.4)->includeNonMatches()->limit(30)]];
            if ($kind === 'person' && isset($probe['birth_name'])) {
                $variants['birth'] = [['name' => $probe['birth_name']] + $probe, fn($q) => $q->includeNonMatches()->limit(20)];
            }
            if (count($probe) > 1) {
                $partial = array_slice($probe, 1, null, true);
                $variants['partial'] = [$partial, fn($q) => $q->includeNonMatches()->limit(20)];
            }
            foreach ($variants as $vn => [$p, $mod]) {
                try {
                    $res = $mod($linker->profile($profile)->asSystem()->unlogged())->match($p);
                    $lines[] = [$profile, $i, $vn, $strip(["s" => $res->status, "id" => $res->runId, "stats" => $res->stats])];
                } catch (\Throwable $e) {
                    $lines[] = [$profile, $i, $vn, 'ERR ' . $e::class . ': ' . $e->getMessage()];
                }
            }
            if ($i < 30) {
                try {
                    $x = $linker->explain($profile, $probe);
                    $explain[] = [$profile, $i, $x === null ? null : array_diff_key((array) $x, ['statementMs' => 1])];
                } catch (\Throwable $e) {
                    $explain[] = [$profile, $i, 'ERR ' . $e::class];
                }
            }
        }
    }
    $write('lookup.ndjson', $lines);
    $write('explain.ndjson', $explain);
    echo "lookup: ", count($lines), " lines\n";
}

$dump = static function (string $profile, string $file) use ($connection, $rows, $names, $write, $json): void {
    $like = str_replace('_', '\_', $names->linkageDedupeName($profile, '')) . '%';
    $tables = $rows("SELECT table_name FROM information_schema.tables WHERE table_name LIKE :l ORDER BY 1", ['l' => $like]);
    $lines = [];
    foreach ($tables as $t) {
        $tn = (string) $t['table_name'];
        $cols = $rows('SELECT column_name, data_type FROM information_schema.columns WHERE table_name = :t ORDER BY ordinal_position', ['t' => $tn]);
        $sel = [];
        foreach ($cols as $c) {
            $cn = (string) $c['column_name'];
            if (str_contains((string) $c['data_type'], 'timestamp') || in_array($cn, ['at', 'created_at', 'updated_at', 'started_at', 'finished_at', 'decided_at', 'seen_at'], true)) {
                continue;
            }
            $sel[] = '"' . $cn . '"::text AS "' . $cn . '"';
        }
        if ($sel === []) {
            continue;
        }
        $suffix = substr($tn, strlen($names->linkageDedupeName($profile, '')));
        if (str_starts_with($suffix, 'parts_')) {
            continue; // the score partitions of a --workers run: bookkeeping of the parallel scoring, no output
        }
        foreach ($rows(sprintf('SELECT %s FROM "%s"', implode(', ', $sel), $tn)) as $r) {
            foreach (['stats', 'cursor'] as $k) {
                if (isset($r[$k]) && is_string($r[$k])) {
                    $d = json_decode($r[$k], true);
                    if (is_array($d)) {
                        unset($d['seconds']);
                        $r[$k] = $d;
                    }
                }
            }
            if (preg_match('/log|erase|forget|audit|anchor/', $suffix) === 1) {
                // random nonces and the digests chained over them differ between two runs of the same code
                foreach ($r as $k => $v) {
                    if (is_string($v) && str_starts_with($v, '\x')) {
                        $r[$k] = '<bytes>';
                    }
                }
            }
            $lines[] = [$suffix, $r];
        }
    }
    usort($lines, static fn($a, $b) => strcmp($json($a), $json($b)));
    $write($file, $lines);
};

if (in_array($phase, ['all', 'dedupe'], true)) {
    DedupeSchema::plan($names, $registry, $fuzzphony)->apply($connection);
    foreach (['person', 'person_plain', 'person_susp', 'company'] as $profile) {
        $res = $run->run($profile, null, $options(4000, true, false, $profile));
        $write("dedupe/$profile-1-result.json", [$strip(["s" => $res->status, "id" => $res->runId, "stats" => $res->stats])]);
        $dump($profile, "dedupe/$profile-1.ndjson");
    }
    // crash on the second score batch, then resume
    $n = 0;
    try {
        $run->run('person_crash', null, $options(3000, true, false, 'person_crash'), static function (string $ph, int $c) use (&$n, $workers): void {
            if ($ph === 'score' && ++$n === ($workers > 1 ? 1 : 2)) {
                throw new \RuntimeException('harness crash');
            }
        });
    } catch (\RuntimeException $e) {
        echo "crash ok: ", $e->getMessage(), "\n";
    }
    $dump('person_crash', 'dedupe/person_crash-failed.ndjson');
    $res = $run->run('person_crash', null, $options(3000, false, true, 'person_crash'));
    $write('dedupe/person_crash-result.json', [$strip(["s" => $res->status, "id" => $res->runId, "stats" => $res->stats])]);
    $dump('person_crash', 'dedupe/person_crash-resumed.ndjson');

    // review pages, clusters, decisions
    foreach (['person', 'person_susp'] as $profile) {
        $after = null;
        $pages = [];
        $seen = [];
        do {
            $page = $linker->profile($profile)->asSystem()->reviewQueue(100, $after);
            $pages[] = $page->toArray();
            foreach ($page->pairs as $pair) {
                $seen[] = $pair;
            }
            $after = $page->next;
        } while ($after !== null && count($pages) < 4);
        $write("review/$profile-queue.ndjson", $pages);
        $ids = $rows(sprintf('SELECT id FROM lk_person ORDER BY md5(id::text) LIMIT 200'));
        $cl = [];
        foreach ($ids as $r) {
            $info = $linker->profile($profile)->asSystem()->clusterOf((int) $r['id']);
            $cl[] = [$r['id'], $info === null ? null : json_decode($json($info), true)];
        }
        $write("review/$profile-clusters.ndjson", $cl);
        $sub = [];
        foreach (array_slice($ids, 0, 20) as $r) {
            $sub[] = [$r['id'], json_decode($json($linker->profile($profile)->asSystem()->subjectReport((int) $r['id'])), true)];
        }
        $write("review/$profile-subject.ndjson", $sub);
        foreach (array_slice($seen, 0, 6) as $i => $pair) {
            $linker->profile($profile)->asSystem()->decide($pair->a, $pair->b, $i % 2 === 0 ? ReviewDecision::Same : ReviewDecision::Different, 'harness');
        }
    }

    // mutate the source, reindex, run again (carry-over, recluster, suspend audit); forget three keys first
    foreach (['person', 'person_susp'] as $profile) {
        $keys = $rows('SELECT a FROM (SELECT DISTINCT a FROM ' . $names->linkageDedupe($profile, 'pairs') . ') x ORDER BY md5(a::text) LIMIT 3');
        foreach ($keys as $k) {
            $write("mutate/$profile-forget-" . $k['a'] . '.json', [json_decode($json($linker->profile($profile)->asSystem()->forget((int) $k['a'], 'erasure')), true)]);
        }
    }
    $connection->execute("UPDATE lk_person SET name = name || 'x' WHERE id IN (SELECT id FROM lk_person ORDER BY md5(id::text || 'u') LIMIT 50)");
    $connection->execute("DELETE FROM lk_person WHERE id IN (SELECT id FROM lk_person ORDER BY md5(id::text || 'd') LIMIT 10)");
    $fuzzphony->reindex('lk_people');
    foreach (['person', 'person_susp'] as $profile) {
        $res = $run->run($profile, null, $options(4000, false, false, $profile));
        $write("dedupe/$profile-2-result.json", [$strip(["s" => $res->status, "id" => $res->runId, "stats" => $res->stats])]);
        $dump($profile, "dedupe/$profile-2.ndjson");
    }
    echo "dedupe done\n";
}

if (in_array($phase, ['all', 'evaluate'], true)) {
    $file = $out . '/truth.csv';
    $fh = fopen($file, 'wb');
    fwrite($fh, "key_a,key_b,label\n");
    $pos = $rows('SELECT a.id AS x, b.id AS y FROM lk_person a JOIN lk_person b ON a.entity_id = b.entity_id AND a.id < b.id ORDER BY md5(a.id::text || b.id::text) LIMIT 1000');
    $neg = $rows('SELECT a.id AS x, b.id AS y FROM lk_person a JOIN lk_person b ON a.id < b.id AND a.entity_id <> b.entity_id AND a.id % 7 = 0 AND b.id % 11 = 0 ORDER BY md5(a.id::text || b.id::text) LIMIT 1000');
    foreach ($pos as $r) {
        fwrite($fh, "{$r['x']},{$r['y']},same\n");
    }
    foreach ($neg as $r) {
        fwrite($fh, "{$r['x']},{$r['y']},different\n");
    }
    fclose($fh);
    $lines = [];
    foreach (['person', 'person_plain'] as $profile) {
        $rep = $linker->profile($profile)->asSystem()->evaluate($file, \Fuzzphony\RecordLinkage\Evaluate\Evaluator::DEFAULT_THRESHOLDS, ['match' => 0.9, 'review' => 0.4], 20);
        $lines[] = [$profile, $strip($rep->toArray())];
    }
    $write('evaluate.ndjson', $lines);
    echo "evaluate done\n";
}
echo "ok\n";
