<?php

declare(strict_types=1);

/*
 * Prints the worst errors of the last finished run in the benchmark database: false merges (clusters holding several true entities),
 * missed duplicates (true entities split over several clusters) and a random sample of the review band. Local only: keys and counts by
 * default; --show-values adds the row values (real personal data for the NC set: never paste them into docs, issues or commits).
 *
 *   FUZZPHONY_BENCH_DSN=... php tools/linkage/real/show-errors.php [--limit=15] [--seed=42] [--show-values]
 */

require __DIR__ . '/../../../vendor/autoload.php';

use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $arg, $m) === 1) {
        $options[$m[1]] = $m[2] ?? false;
    }
}
$dsn = (string) getenv('FUZZPHONY_BENCH_DSN');
if (preg_match('/dbname=fz_bench\w*/', $dsn) !== 1) {
    fwrite(\STDERR, "FUZZPHONY_BENCH_DSN must point to the throwaway fz_bench database of a finished run.\n");
    exit(2);
}
$limit = max(1, (int) ($options['limit'] ?? 15));
$seed = (string) ($options['seed'] ?? '42');
$values = isset($options['show-values']);
$pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$names = new Names();
$clusters = $names->linkageDedupe('bench', 'clusters');
$review = $names->linkageDedupe('bench', 'review');
$all = static fn(string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$columns = array_values(array_filter(array_column($all("SELECT column_name FROM information_schema.columns WHERE table_name = 'rb_data' ORDER BY ordinal_position"), 'column_name'), static fn(string $c): bool => !in_array($c, ['id', 'entity', 'truth_key', 'src'], true)));
$show = static function (array $ids) use ($pdo, $columns, $values): string {
    if (!$values || $ids === []) {
        return implode(',', $ids);
    }
    $rows = $pdo->query('SELECT id, ' . implode(', ', $columns) . ' FROM rb_data WHERE id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

    return "\n      " . implode("\n      ", array_map(static fn(array $r): string => json_encode($r, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR), $rows));
};

echo "== False merges: the clusters with the most true entities mixed (cluster, size, entities, member ids)\n";
foreach ($all("SELECT c.cluster_id, count(*) AS n, count(DISTINCT d.entity) AS e, (array_agg(d.id ORDER BY d.id))[1:8] AS ids FROM $clusters c JOIN rb_data d ON d.id = c.id GROUP BY c.cluster_id HAVING count(DISTINCT d.entity) > 1 ORDER BY count(DISTINCT d.entity) DESC, count(*) DESC, c.cluster_id LIMIT $limit") as $r) {
    printf("  cluster %s: %d rows, %d entities, ids %s\n", $r['cluster_id'], $r['n'], $r['e'], $show(array_map('intval', explode(',', trim((string) $r['ids'], '{}')))));
}
echo "\n== Missed duplicates: the true entities split over the most clusters (entity, rows, clusters, member ids)\n";
foreach ($all("SELECT d.entity, count(*) AS n, count(DISTINCT coalesce(c.cluster_id, -d.id)) AS k, (array_agg(d.id ORDER BY d.id))[1:8] AS ids FROM rb_data d LEFT JOIN $clusters c ON c.id = d.id GROUP BY d.entity HAVING count(DISTINCT coalesce(c.cluster_id, -d.id)) > 1 ORDER BY count(DISTINCT coalesce(c.cluster_id, -d.id)) DESC, count(*) DESC, d.entity LIMIT $limit") as $r) {
    printf("  entity %s: %d rows in %d clusters, ids %s\n", $r['entity'], $r['n'], $r['k'], $show(array_map('intval', explode(',', trim((string) $r['ids'], '{}')))));
}
$total = Coerce::int($all("SELECT count(*) AS n FROM $review")[0]['n']);
printf("\n== Review band: %d pairs, a seeded random sample of %d (a, b, probability, same entity?)\n", $total, $limit);
foreach ($all(sprintf("SELECT r.a, r.b, r.probability, (da.entity = db.entity) AS same FROM %s r JOIN rb_data da ON da.id = r.a JOIN rb_data db ON db.id = r.b ORDER BY md5(%s || r.a::text || ':' || r.b::text) LIMIT %d", $review, $pdo->quote($seed), $limit)) as $r) {
    printf("  %d - %d  p=%.3f  %s%s\n", $r['a'], $r['b'], $r['probability'], $r['same'] ? 'same entity' : 'different', $values ? $show([(int) $r['a'], (int) $r['b']]) : '');
}
