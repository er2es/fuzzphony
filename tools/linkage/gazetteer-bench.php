<?php

declare(strict_types=1);

/*
 * Informational: what a place gazetteer changes on the generator's tables (tools/linkage/generate.sql), no CI gate.
 *
 *   php tools/linkage/gazetteer-bench.php <gazetteer dir> [--locale=hu] [--limit=200000]      (env FUZZPHONY_LINKAGE_DSN)
 *
 * True pairs = two rows of one entity with different non-empty birth places; false pairs = rows of different entities (same count, md5 order).
 * Per level: how many pairs the PlaceComparator puts there without and with the gazetteer. A true pair that moves to exact/close is recovered
 * evidence; a false pair that does is the price. Place comparison is PHP only, so the retrieval (blocking) recall is not touched.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;

$dir = $argv[1] ?? null;
if (!is_string($dir) || !is_dir($dir)) {
    fwrite(STDERR, "usage: php tools/linkage/gazetteer-bench.php <gazetteer dir> [--locale=hu] [--limit=N]\n");
    exit(2);
}
$options = getopt('', ['locale:', 'limit:']);
$locale = is_string($options['locale'] ?? null) ? $options['locale'] : 'hu';
$limit = is_string($options['limit'] ?? null) ? (int) $options['limit'] : 200000;
$env = getenv('FUZZPHONY_LINKAGE_DSN');
$pdo = new PDO(is_string($env) && $env !== '' ? $env : 'pgsql:host=127.0.0.1;port=55438;dbname=fzgen;user=fuzzphony;password=fuzzphony', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$sets = [
    'true pairs' => "SELECT a.birth_place AS x, b.birth_place AS y FROM lk_person a JOIN lk_person b ON a.entity_id = b.entity_id AND a.id < b.id WHERE a.locale = :l AND b.locale = :l AND coalesce(a.birth_place, '') <> '' AND coalesce(b.birth_place, '') <> '' AND a.birth_place <> b.birth_place LIMIT $limit",
    'false pairs' => "SELECT a.birth_place AS x, b.birth_place AS y FROM (SELECT birth_place, row_number() OVER (ORDER BY md5(id::text)) AS n FROM lk_person WHERE locale = :l AND coalesce(birth_place, '') <> '') a JOIN (SELECT birth_place, row_number() OVER (ORDER BY md5(id::text || 'x')) AS n FROM lk_person WHERE locale = :l AND coalesce(birth_place, '') <> '') b ON a.n = b.n AND a.birth_place <> b.birth_place LIMIT $limit",
];
$off = new PlaceComparator(PackLoader::load([$locale]));
$on = new PlaceComparator(PackLoader::load([$locale], [], [$dir]));
foreach ($sets as $label => $sql) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['l' => $locale]);
    $table = [];
    $examples = [];
    $n = 0;
    /** @var list<array{x: string, y: string}> $rows */
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        ++$n;
        $before = $off->compare($row['x'], $row['y'])->level;
        $after = $on->compare($row['x'], $row['y'])->level;
        $key = $before . ' -> ' . $after;
        $table[$key] = ($table[$key] ?? 0) + 1;
        if ($before !== $after && count($examples[$key] ?? []) < 3) {
            $examples[$key][] = $row['x'] . ' / ' . $row['y'];
        }
    }
    ksort($table);
    printf("%s: %d\n", $label, $n);
    foreach ($table as $key => $count) {
        $changed = explode(' -> ', $key);
        printf("  %-28s %8d%s\n", $key, $count, $changed[0] !== $changed[1] ? '  e.g. ' . implode('; ', $examples[$key]) : '');
    }
}
