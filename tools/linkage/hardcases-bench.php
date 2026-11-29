<?php

declare(strict_types=1);

/*
 * The hard cases of the generator, measured per flag: how often the true match is retrieved and ranked first, how precise the verdicts are,
 * and how often a DISTINCT look-alike (twin, sibling, father/son, namesake, same-name company) is taken for the match. It is the baseline
 * that blocking / scoring improvements (name-less passes, bonus/penalty and veto rules) are compared against.
 *
 *   php tools/linkage/hardcases-bench.php [--setup] [--profile=person|company] [--per-flag=400] [--sample=20000] [--random-pairs=200000]
 *        [--seed=42] [--no-trigram] [--md]            (env FUZZPHONY_LINKAGE_DSN; the tables come from generate.sql, 100k rows seed 42 for the README)
 *        [--variant=baseline|rules|rules+birth] [--weights-cache=<dir>] [--explain=<flag>]
 *
 * --variant=rules adds the birth_date + mother_name pass and the rules of rules-person.php / rules-company.php; rules+birth also probes the
 * birth name. --weights-cache keeps the trained model per profile and variant in <dir> (the training does not read the rules). --explain=<flag>
 * writes the explanation of the look-alikes of that flag still at P >= 0.95 (trained weights, ids not hidden) to stderr.
 *
 * Per profile and weights (comparator priors; weights trained without labels by the Trainer, as train-bench.php) and per flag it probes
 * up to --per-flag rows that carry the flag (md5 order; for the corruption flags only rows whose entity has another row, for the hard
 * negative flags any row), with the lookup (limit 100, non-matches included, the probe row itself excluded):
 *   recall   share of the probes with a true match whose true match is among the candidates (any P)
 *   top1/top5 the true match is the candidate with the highest P / among the 5 highest
 *   rev      a true match with P >= 0.5 (review) exists
 *   prec     precision of the predicted pairs (candidates with P >= t, other than the probe) at t = 0.5 / 0.95, over the group's probes
 *   fm       false-match rate: share of the probes with a candidate of ANOTHER entity at P >= t (0.5 / 0.95)
 * entity_id and flags are read only here to measure, never by the library.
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

$options = getopt('', ['setup', 'profile:', 'per-flag:', 'sample:', 'random-pairs:', 'seed:', 'no-trigram', 'md', 'weights-cache:', 'variant:', 'explain:']);
$int = static fn(string $name, int $default): int => isset($options[$name]) && is_string($options[$name]) ? (int) $options[$name] : $default;
$env = getenv('FUZZPHONY_LINKAGE_DSN');
$dsn = is_string($env) && $env !== '' ? $env : 'pgsql:host=127.0.0.1;port=55450;dbname=fz_test;user=postgres;password=pw';
$connection = new PdoConnection(new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
$perFlag = $int('per-flag', 400);
$trigram = !isset($options['no-trigram']);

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
// --variant=rules: the name-less passes and the scoring rules of the README's 'after' tables; rules+birth also probes the birth name
$variant = isset($options['variant']) && is_string($options['variant']) ? $options['variant'] : 'baseline';
if ($variant !== 'baseline') {
    $profiles['person']['block'] = ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], ['key' => 'birth_date', 'swapped' => true, 'with' => 'mother_name'], 'name'];
    $profiles['person']['rules'] = require __DIR__ . '/rules-person.php';
    $profiles['company']['rules'] = require __DIR__ . '/rules-company.php';
}
// the probe columns: as train-bench.php (birth_name is not probed: it is only the alsoAgainst field of name in the index, a profile cannot carry it in a probe)
$sets = [
    'person' => ['lk_person', ['name', ...($variant === 'rules+birth' ? ['birth_name'] : []), 'mother_name', 'birth_date', 'birth_place', 'tax_id']],
    'company' => ['lk_company', ['name', 'tax_number', 'reg_number', 'city']],
];
// flag groups: [label, kind, flag, hidden probe columns]; kind 'c' = a corruption (probes need another row of their entity), 'h' = a hard negative (any row),
// 'a' = any row. A group with hidden columns probes the same rows with those columns left out (what the lookup does for a probe that has no id: the
// en persons have no tax id at all, 12 % of the hu ones miss it, and the id passes are the only ones that do not depend on the name).
/**
 * @param list<string> $flags
 * @param list<string> $hide
 *
 * @return list<array{string, string, string, list<string>}>
 */
function plain(array $flags, string $kind, array $hide = []): array
{
    return array_map(static fn(string $f): array => [$f . ($hide === [] ? '' : ', ' . implode(' + ', $hide) . ' hidden'), $kind, $f, $hide], $flags);
}
$groups = [
    'person' => [
        ['(any row)', 'a', null, []],
        ...plain(['nickname', 'typo', 'married_form', 'second_marriage', 'mother_married_form', 'hyphenated_family', 'second_given_dropped', 'second_given_initial',
            'given_initial', 'title_noise', 'place_typo', 'place_alias'], 'c'),
        ...plain(['twin', 'sibling', 'parent_child', 'namesake'], 'h'),
        ['(any row), tax_id hidden', 'a', null, ['tax_id']],
        ...plain(['married_form', 'second_marriage', 'hyphenated_family'], 'c', ['tax_id']),
        ...plain(['twin', 'sibling', 'parent_child', 'namesake'], 'h', ['tax_id']),
    ],
    'company' => [
        ['(any row)', 'a', null, []],
        ...plain(['typo', 'legal_form_changed', 'legal_form_dropped', 'renamed_company', 'relocated'], 'c'),
        ...plain(['namesake_company'], 'h'),
        ['(any row), tax_number + reg_number hidden', 'a', null, ['tax_number', 'reg_number']],
        ...plain(['renamed_company', 'relocated'], 'c', ['tax_number', 'reg_number']),
        ...plain(['namesake_company'], 'h', ['tax_number', 'reg_number']),
    ],
];
$definitions = array_values(array_map(static fn(string $name, array $config): ProfileDefinition => ProfileLoader::fromArray($name, $config), array_keys($profiles), $profiles));
$fuzzphony = new Fuzzphony(new PostgresEngine($connection, indexRequirements: new LinkageIndexes(static fn(): array => $definitions)), new IndexRegistry([$people, $companies]));
if (isset($options['setup'])) {
    $started = microtime(true);
    $fuzzphony->schema()->apply($connection);
    $fuzzphony->reindex('lk_people');
    $fuzzphony->reindex('lk_companies');
    $connection->execute('ANALYZE');
    printf("setup (schema + reindex of both): %.1f s\n", microtime(true) - $started);
}
$connection->execute('CREATE INDEX IF NOT EXISTS lk_person_entity ON lk_person (entity_id)');
$connection->execute('CREATE INDEX IF NOT EXISTS lk_company_entity ON lk_company (entity_id)');

$only = isset($options['profile']) && is_string($options['profile']) ? $options['profile'] : null;
$registry = new ProfileRegistry($fuzzphony->registry());
foreach ($definitions as $definition) {
    $registry->register($definition, 'hardcases-bench');
}
$trainer = new Trainer($fuzzphony, $connection, $registry);
$train = new TrainOptions(sample: $int('sample', 20000), randomPairs: $int('random-pairs', 200000), seed: $int('seed', 42));
$thresholds = ['0.5' => 0.5, '0.95' => 0.95];

foreach ($sets as $profile => [$table, $columns]) {
    if ($only !== null && $only !== $profile) {
        continue;
    }
    $definition = $registry->get($profile);
    $total = Coerce::int($connection->fetchValue("SELECT count(*) FROM {$table}"));
    $started = microtime(true);
    // --weights-cache=<dir>: the trained model per profile and variant (the training does not read the rules)
    $cache = isset($options['weights-cache']) && is_string($options['weights-cache']) ? $options['weights-cache'] . '/' . $profile . '-' . $variant . '.model' : null;
    $cached = $cache !== null && is_file($cache) ? unserialize((string) file_get_contents($cache), ['allowed_classes' => [Model::class]]) : null;
    $trained = $cached instanceof Model ? $cached : $trainer->train($profile, null, $train)->model;
    if ($cache !== null && !$cached instanceof Model) {
        file_put_contents($cache, serialize($trained));
    }
    printf("\n## %s (%d rows): trained in %.1f s%s, lambda %.4f\n", $profile, $total, microtime(true) - $started, $cached instanceof Model ? ' (cached)' : '', $trained->lambda);
    $models = ['priors' => Model::fromPriors(ComparatorFactory::build($definition, PackLoader::load($definition->locales))), 'trained' => $trained];

    $entity = [];
    $flagsOf = [];
    foreach ($connection->fetchAll(sprintf("SELECT id, entity_id, array_to_string(flags, ',') AS flags FROM %s", $table)) as $r) {
        $entity[Coerce::int($r['id'])] = Coerce::int($r['entity_id']);
        $flagsOf[Coerce::int($r['id'])] = explode(',', Coerce::str($r['flags'] ?? ''));
    }
    $select = implode(', ', array_map(static fn(string $c): string => 't.' . $c . ($c === 'birth_date' ? '::text' : ''), $columns));
    $probes = [];
    $members = [];
    foreach ($groups[$profile] as [$label, $kind, $flag, $hide]) {
        $where = $flag === null ? 'true' : "'" . $flag . "' = ANY(t.flags)";
        if ($kind !== 'h') {
            $where .= " AND EXISTS (SELECT 1 FROM {$table} o WHERE o.entity_id = t.entity_id AND o.id <> t.id)";
        }
        $rows = $connection->fetchAll(sprintf('SELECT t.id, t.entity_id, %s FROM %s t WHERE %s ORDER BY md5(t.id::text) LIMIT %d', $select, $table, $where, $perFlag));
        $members[$label] = [];
        foreach ($rows as $row) {
            $key = Coerce::int($row['id']) . '|' . implode(',', $hide);
            $probes[$key] = [$row, $hide];
            $members[$label][] = $key;
        }
    }
    $others = [];
    foreach ($connection->fetchAll(sprintf('SELECT t.id, count(*) AS n FROM %1$s t JOIN %1$s o ON o.entity_id = t.entity_id AND o.id <> t.id WHERE t.id IN (%2$s) GROUP BY t.id', $table, implode(',', $probes === [] ? [0] : array_unique(array_map(static fn(array $p): int => Coerce::int($p[0]['id']), array_values($probes)))))) as $r) {
        $others[Coerce::int($r['id'])] = Coerce::int($r['n']);
    }

    foreach ($models as $label => $model) {
        $weights = (new InMemoryWeights())->set($profile, null, new Weights(1, $model));
        $linker = Linker::postgres($fuzzphony, [$profile => $profiles[$profile]], $weights);
        $query = $linker->profile($profile)->unlogged()->includeNonMatches()->limit(100);
        $started = microtime(true);
        $found = [];
        $explained = 0;
        foreach ($probes as $key => [$row, $hide]) {
            $id = Coerce::int($row['id']);
            $probe = [];
            foreach ($columns as $c) {
                $probe[$c] = is_string($row[$c]) && !in_array($c, $hide, true) ? $row[$c] : null;
            }
            $list = [];
            foreach ($query->match($probe)->candidates as $c) {
                if ((int) $c->id !== $id) {
                    $list[] = [(int) $c->id, $c->probability];
                    // --explain=<flag>: the explanation of the look-alikes that still reach 0.95 (a diagnosis of the rules, to stderr)
                    if (isset($options['explain']) && $label === 'trained' && $hide === [] && $c->probability >= 0.95 && $entity[(int) $c->id] !== $entity[$id]
                        && in_array($options['explain'], $flagsOf[$id] ?? [], true) && ++$explained <= 25) {
                        fprintf(STDERR, "%d vs %d P %.4f: %s
", $id, $c->id, $c->probability, implode(' ', array_map(static fn($f): string => sprintf('%s=%s%s(%.1f)', $f->name, $f->level, $f->note !== null ? '/' . $f->note : '', $f->weight), $c->fields)));
                    }
                }
            }
            usort($list, static fn(array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);
            $found[$key] = $list;
        }
        printf("\n%s weights (%d probes in %.1f s)\n\n", $label, count($probes), microtime(true) - $started);
        printf("| flag | probes | with true | recall | top1 | top5 | review hit | prec@0.5 | prec@0.95 | fm@0.5 | fm@0.95 |\n|---|---|---|---|---|---|---|---|---|---|---|\n");
        foreach ($groups[$profile] as [$label, $kind, $flag, $hide]) {
            $n = count($members[$label]);
            $withTrue = $rec = $top1 = $top5 = $review = 0;
            $pred = ['0.5' => 0, '0.95' => 0];
            $good = $pred;
            $fm = $pred;
            foreach ($members[$label] as $key) {
                $id = (int) $key;
                $truth = $entity[$id];
                $list = $found[$key];
                if (($others[$id] ?? 0) > 0) {
                    ++$withTrue;
                    $rec += array_filter($list, static fn(array $c): bool => $entity[$c[0]] === $truth) !== [] ? 1 : 0;
                    $top1 += $list !== [] && $entity[$list[0][0]] === $truth ? 1 : 0;
                    $top5 += array_filter(array_slice($list, 0, 5), static fn(array $c): bool => $entity[$c[0]] === $truth) !== [] ? 1 : 0;
                    $review += array_filter($list, static fn(array $c): bool => $entity[$c[0]] === $truth && $c[1] >= 0.5) !== [] ? 1 : 0;
                }
                foreach ($thresholds as $key => $t) {
                    $wrong = false;
                    foreach ($list as [$cid, $p]) {
                        if ($p >= $t) {
                            ++$pred[$key];
                            $same = $entity[$cid] === $truth;
                            $good[$key] += $same ? 1 : 0;
                            $wrong = $wrong || !$same;
                        }
                    }
                    $fm[$key] += $wrong ? 1 : 0;
                }
            }
            $pc = static fn(int $a, int $b): string => $b === 0 ? '-' : sprintf('%.1f', 100 * $a / $b);
            printf(
                "| %s | %d | %d | %s | %s | %s | %s | %s | %s | %s | %s |\n",
                $label,
                $n,
                $withTrue,
                $pc($rec, $withTrue),
                $pc($top1, $withTrue),
                $pc($top5, $withTrue),
                $pc($review, $withTrue),
                $pc($good['0.5'], $pred['0.5']),
                $pc($good['0.95'], $pred['0.95']),
                $pc($fm['0.5'], $n),
                $pc($fm['0.95'], $n),
            );
        }
    }
}
