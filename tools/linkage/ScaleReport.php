<?php

declare(strict_types=1);

namespace Fuzzphony\Tools\Linkage;

/**
 * The pure parts of tools/linkage/scale-bench.php: percentiles, duration and size parsing, the DSN guard, the result file (one JSON per
 * run, a step is written when it ends, so an interrupted run resumes), the parser of lookup-bench.php's text output, the decision gates
 * of the scale spec and the markdown rendering. No database, no clock, no process: everything here is unit tested.
 */
final class ScaleReport
{
    public const int SCHEMA = 1;

    /** @param list<float|int> $sorted ascending */
    public static function percentile(array $sorted, float $p): float
    {
        if ($sorted === []) {
            return 0.0;
        }

        return (float) $sorted[max(0, (int) ceil($p * count($sorted)) - 1)];
    }

    /** "90", "90s", "30m", "2h" to seconds. */
    public static function duration(string $text): int
    {
        if (preg_match('/^\s*(\d+)\s*(s|m|h)?\s*$/i', $text, $m) !== 1) {
            throw new \InvalidArgumentException(sprintf('Not a duration: "%s" (use 90s, 30m or 2h).', $text));
        }

        return (int) $m[1] * match (strtolower($m[2] ?? 's')) {
            'm' => 60,
            'h' => 3600,
            default => 1,
        };
    }

    /** "512", "64kB", "2GB", "1.5GiB", "7.75GiB" to bytes (binary multiples, as docker and postgres print them). */
    public static function bytes(string $text): int
    {
        if (preg_match('/^\s*([\d.]+)\s*([kmgt]?)i?b?\s*$/i', $text, $m) !== 1) {
            throw new \InvalidArgumentException(sprintf('Not a size: "%s".', $text));
        }

        $power = $m[2] === '' ? 0 : 1 + (int) strpos('kmgt', strtolower($m[2]));

        return (int) round((float) $m[1] * 1024 ** $power);
    }

    /** The tool refuses a database whose name does not mark it as a throwaway benchmark database (guards the demo stack). */
    public static function guardDsn(string $dsn): void
    {
        if (preg_match('/(?:^|[;\s])dbname=([^;\s]+)/', $dsn, $m) !== 1 || preg_match('/^(fz_scale|lk_)/', $m[1]) !== 1) {
            throw new \InvalidArgumentException('Refusing to run: the database name must start with fz_scale or lk_ (a benchmark database, never a real one).');
        }
    }

    /**
     * @param array<string, int|float> $before
     * @param array<string, int|float> $after
     *
     * @return array<string, int|float>
     */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach ($after as $key => $value) {
            $out[$key] = $value - ($before[$key] ?? 0);
        }

        return $out;
    }

    /**
     * Cluster sizes into the spec's buckets: 1, 2, 3, 4, 5-10, 11-50, "> cap" (a size above the cap lands in the last bucket, a size
     * between 51 and the cap in "11-50+" so nothing is lost).
     *
     * @param array<int|string, int> $sizes size => number of clusters
     *
     * @return array<int|string, int>
     */
    public static function histogram(array $sizes, int $cap): array
    {
        $out = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5-10' => 0, '11-50' => 0, '> ' . $cap => 0];
        foreach ($sizes as $size => $count) {
            $n = (int) $size;
            $bucket = match (true) {
                $n <= 4 => (string) $n,
                $n <= 10 => '5-10',
                $n <= 50 && $n <= $cap => '11-50',
                default => '> ' . $cap,
            };
            $out[$bucket] = ($out[$bucket] ?? 0) + $count;
        }

        return $out;
    }

    /** @return array<string, mixed> the result file, or a fresh skeleton */
    public static function load(string $path): array
    {
        if (!is_file($path)) {
            return ['schema' => self::SCHEMA, 'meta' => [], 'steps' => [], 'verdicts' => [], 'notes' => []];
        }
        $data = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['schema'] ?? null) !== self::SCHEMA) {
            throw new \RuntimeException(sprintf('%s is not a schema %d result file.', $path, self::SCHEMA));
        }

        $out = [];
        foreach ($data as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /** @param array<string, mixed> $data written atomically (temp file + rename) so a killed run never leaves half a file */
    public static function save(string $path, array $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0o777, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create ' . $dir);
        }
        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($data, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
        rename($tmp, $path);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public static function withStep(array $data, string $name, array $step): array
    {
        $steps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
        $steps[$name] = $step;
        $data['steps'] = $steps;

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function hasStep(array $data, string $name): bool
    {
        return is_array($data['steps'] ?? null) && isset($data['steps'][$name]);
    }

    /**
     * lookup-bench.php prints, per profile, a summary line, a latency line and (with --frequent) a frequent-names line, and with --explain
     * "Seq Scan on the sidecar: none|YES".
     *
     * @return array<string, mixed>
     */
    public static function parseLookup(string $output): array
    {
        $out = [];
        if (preg_match('/rows (\d+), probes (\d+): candidate recall \(pairs\) ([\d.]+)%, probes with >= 1 true match ([\d.]+)%, avg scored ([\d.]+), capped ([\d.]+)%/', $output, $m) === 1) {
            $out += ['rows' => (int) $m[1], 'probes' => (int) $m[2], 'recall' => (float) $m[3], 'any_match' => (float) $m[4], 'avg_scored' => (float) $m[5], 'capped' => (float) $m[6]];
        }
        if (preg_match('/latency ms p50 ([\d.]+)\s+p95 ([\d.]+)\s+p99 ([\d.]+)\s+max ([\d.]+) \| SQL p50 ([\d.]+) p95 ([\d.]+)/', $output, $m) === 1) {
            $out += ['p50' => (float) $m[1], 'p95' => (float) $m[2], 'p99' => (float) $m[3], 'max' => (float) $m[4], 'sql_p50' => (float) $m[5], 'sql_p95' => (float) $m[6]];
        }
        if (preg_match('/frequent names \((\d+)\): latency p50 ([\d.]+) p95 ([\d.]+) p99 ([\d.]+) max ([\d.]+)/', $output, $m) === 1) {
            $out['frequent'] = ['n' => (int) $m[1], 'p50' => (float) $m[2], 'p95' => (float) $m[3], 'p99' => (float) $m[4], 'max' => (float) $m[5]];
        }
        if (preg_match('/Seq Scan on the sidecar: (none|YES)/', $output, $m) === 1) {
            $out['seq_scan'] = $m[1] === 'YES';
        }

        return $out;
    }

    /** "1.5GiB / 7.75GiB" (docker stats MemUsage) to the used megabytes. */
    public static function dockerMemMb(string $usage): float
    {
        $used = trim(explode('/', $usage)[0]);

        return self::bytes($used) / 1048576;
    }

    /**
     * The decision gates of the scale spec (section 6), evaluated on the measured 1M numbers. A gate whose input was not measured is
     * reported with fired = null (never silently passed).
     *
     * @param array<string, mixed> $data the result file
     *
     * @return list<array{gate: string, what: string, value: string, threshold: string, fired: ?bool}>
     */
    public static function gates(array $data): array
    {
        $steps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
        $get = static function (string $step, string ...$path) use ($steps): mixed {
            $entry = $steps[$step] ?? null;
            $v = is_array($entry) ? ($entry['data'] ?? null) : null;
            foreach ($path as $key) {
                if (!is_array($v) || !array_key_exists($key, $v)) {
                    return null;
                }
                $v = $v[$key];
            }

            return $v;
        };
        $profiles = ['person', 'company'];
        $each = static function (string $stepPrefix, string ...$path) use ($get, $profiles): array {
            $out = [];
            foreach ($profiles as $p) {
                $v = $get($stepPrefix . '.' . $p, ...$path);
                if (is_int($v) || is_float($v) || is_bool($v)) {
                    $out[$p] = $v;
                }
            }

            return $out;
        };
        $verdicts = [];
        $add = static function (string $gate, string $what, ?string $value, string $threshold, ?bool $fired) use (&$verdicts): void {
            $verdicts[] = ['gate' => $gate, 'what' => $what, 'value' => $value ?? 'not measured', 'threshold' => $threshold, 'fired' => $value === null ? null : $fired];
        };
        $fmt = static function (array $byProfile, string $unit = ''): ?string {
            $parts = [];
            foreach ($byProfile as $k => $v) {
                $parts[] = $k . ' ' . (is_bool($v) ? ($v ? 'yes' : 'no') : (is_int($v) || is_float($v) ? (string) round($v, 2) : '?') . $unit);
            }

            return $parts === [] ? null : implode(', ', $parts);
        };

        $seq = $each('lookup', 'seq_scan');
        $add('G1', 'Seq Scan on the sidecar in a lookup pass', $fmt($seq), 'any', in_array(true, $seq, true));

        $p95 = $each('lookup', 'p95') + [];
        $p99 = $each('lookup', 'p99');
        foreach (['person', 'company'] as $p) {
            $f95 = $get('lookup.' . $p, 'frequent', 'p95');
            $f99 = $get('lookup.' . $p, 'frequent', 'p99');
            $p95[$p . ' (frequent names)'] = is_float($f95) || is_int($f95) ? $f95 : null;
            $p99[$p . ' (frequent names)'] = is_float($f99) || is_int($f99) ? $f99 : null;
        }
        $p95 = array_filter($p95, static fn(mixed $v): bool => $v !== null);
        $p99 = array_filter($p99, static fn(mixed $v): bool => $v !== null);
        $add('G2', 'lookup latency', $fmt($p95, ' ms p95') === null ? null : $fmt($p95, ' ms p95') . '; ' . $fmt($p99, ' ms p99'), 'p95 > 150 ms or p99 > 400 ms', ($p95 !== [] && max($p95) > 150) || ($p99 !== [] && max($p99) > 400));

        $maxPairs = $each('dedupe', 'blocks', 'max_pairs');
        $top10 = $each('dedupe', 'blocks', 'top10_share');
        $add('G3', 'pairs of the largest block / share of the top 10 blocks', $maxPairs === [] ? null : ($fmt($maxPairs) . '; ' . $fmt($top10)), '> 5,000,000 pairs or > 40 %', ($maxPairs !== [] && max($maxPairs) > 5_000_000) || ($top10 !== [] && max($top10) > 0.4));

        $pairsS = $each('dedupe', 'seconds', 'pairs');
        $temp = $each('dedupe', 'temp_mb');
        $cand = $each('dedupe', 'cand_mb');
        $add('G4', 'P phase wall time / temp files / cand table', $pairsS === [] ? null : $fmt($pairsS, ' s') . '; temp ' . $fmt($temp, ' MB') . '; cand ' . $fmt($cand, ' MB'), '> 20 min or temp > 20 GB or cand > 30 GB', ($pairsS !== [] && max($pairsS) > 1200) || ($temp !== [] && max($temp) > 20480) || ($cand !== [] && max($cand) > 30720));

        $score = $each('dedupe', 'seconds', 'score');
        $add('G5', 'S phase (scoring) wall time', $fmt($score, ' s'), '> 12 h (note only)', $score !== [] && max($score) > 43200);

        $php = $each('dedupe', 'php_peak_mb');
        $add('G6', 'PHP peak of the dedupe run (C phase holds the graph)', $fmt($php, ' MB'), '> 2048 MB', $php !== [] && max($php) > 2048);

        $upd = $get('writes', 'bulk', 'sidecar_upd');
        $updSingle = $get('writes', 'nonindexed', 'sidecar_upd');
        $walW = $get('writes', 'bulk', 'wal_per_row');
        $walC = $get('writes', 'bulk', 'control_wal_per_row');
        $touched = (is_numeric($upd) && $upd > 0) || (is_numeric($updSingle) && $updSingle > 0);
        $add('G7', 'non-indexed UPDATE writes the sidecar / WAL per row vs control', is_numeric($upd) ? sprintf('sidecar n_tup_upd +%d (bulk), +%d (single); WAL/row %s vs control %s', $upd, is_numeric($updSingle) ? $updSingle : 0, is_numeric($walW) ? round((float) $walW) : '?', is_numeric($walC) ? round((float) $walC) : '?') : null, 'any sidecar write; WAL > 1.5x control + 100 B only if the sidecar was touched', $touched && is_numeric($walW) && is_numeric($walC) && $walW > 1.5 * $walC + 100 ? true : $touched);

        $eW = $get('writes', 'bulk', 'seconds');
        $eC = $get('writes', 'bulk', 'control_seconds');
        $add('G7b', 'trigger function call cost, bulk 1 % non-indexed update', is_numeric($eW) && is_numeric($eC) ? sprintf('%.2f s vs control %.2f s (+%.0f %%)', $eW, $eC, 100 * ($eW - $eC) / max(0.001, (float) $eC)) : null, '> +25 % of the control (and >= 0.25 s)', is_numeric($eW) && is_numeric($eC) && ($eW - $eC) / max(0.001, (float) $eC) > 0.25 && $eW - $eC >= 0.25);

        $deep = $get('doctor', 'deep_s');
        $add('G8', 'doctor --deep (orphan check)', is_numeric($deep) ? round((float) $deep, 1) . ' s' : null, '> 60 s', is_numeric($deep) && $deep > 60);
        $plain = $get('doctor', 'plain_s');
        $add('G9', 'plain doctor', is_numeric($plain) ? round((float) $plain, 1) . ' s' : null, '> 10 s', is_numeric($plain) && $plain > 10);
        $reindex = $get('index', 'reindex_s');
        $add('G10', 'index build / reindex', is_numeric($reindex) ? round((float) $reindex, 1) . ' s' : null, '> 90 min (note only)', is_numeric($reindex) && $reindex > 5400);
        $wal = $each('dedupe', 'wal_mb');
        $tables = $each('dedupe', 'source_mb');
        $ratio = [];
        foreach ($wal as $p => $mb) {
            if (isset($tables[$p]) && (float) $tables[$p] > 0) {
                $ratio[$p] = (float) $mb / (float) $tables[$p];
            }
        }
        $add('G11', 'WAL of the dedupe run / source table size', $fmt($ratio, 'x'), '> 5x (note only)', $ratio !== [] && max($ratio) > 5);

        return $verdicts;
    }

    /** @param array<string, mixed> $data the result file */
    public static function markdown(array $data): string
    {
        $steps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
        $cell = static function (array $step, string ...$path): string {
            $v = $step['data'] ?? null;
            foreach ($path as $key) {
                $v = is_array($v) && array_key_exists($key, $v) ? $v[$key] : null;
            }

            return is_int($v) || is_float($v) ? (string) round((float) $v, 2) : (is_string($v) ? $v : '-');
        };
        $lines = ['| profile | lookup p50/p95/p99 ms | recall % | train s | dedupe s (K/P/S/C/R) | candidates | clusters | F1 pairwise | PHP peak MB | PG RSS MB |', '|---|---|---|---|---|---|---|---|---|---|'];
        foreach (['person', 'company'] as $p) {
            $lookup = is_array($steps['lookup.' . $p] ?? null) ? $steps['lookup.' . $p] : [];
            $train = is_array($steps['train.' . $p] ?? null) ? $steps['train.' . $p] : [];
            $dedupe = is_array($steps['dedupe.' . $p] ?? null) ? $steps['dedupe.' . $p] : [];
            if ($lookup === [] && $train === [] && $dedupe === []) {
                continue;
            }
            $phase = static fn(string $k): string => $cell($dedupe, 'seconds', $k);
            $lines[] = sprintf(
                '| %s | %s / %s / %s | %s | %s | %s (%s/%s/%s/%s/%s) | %s | %s | %s | %s | %s |',
                $p,
                $cell($lookup, 'p50'),
                $cell($lookup, 'p95'),
                $cell($lookup, 'p99'),
                $cell($lookup, 'recall'),
                is_numeric($train['seconds'] ?? null) ? (string) round((float) $train['seconds'], 1) : '-',
                is_numeric($dedupe['seconds'] ?? null) ? (string) round((float) $dedupe['seconds'], 1) : '-',
                $phase('keys'),
                $phase('pairs'),
                $phase('score'),
                $phase('cluster'),
                $phase('swap'),
                $cell($dedupe, 'candidates'),
                $cell($dedupe, 'clusters'),
                $cell($dedupe, 'pairwise', 'f1'),
                $cell($dedupe, 'php_peak_mb'),
                is_numeric($dedupe['pg_rss_max_mb'] ?? null) ? (string) round((float) $dedupe['pg_rss_max_mb']) : '-',
            );
        }
        $fired = array_values(array_filter(self::gates($data), static fn(array $g): bool => $g['fired'] === true));
        $lines[] = '';
        $lines[] = 'Gates fired: ' . ($fired === [] ? 'none' : implode(', ', array_map(static fn(array $g): string => $g['gate'], $fired)));
        $lines[] = '';
        $lines[] = '| gate | what | value | threshold | fired |';
        $lines[] = '|---|---|---|---|---|';
        foreach (self::gates($data) as $g) {
            $lines[] = sprintf('| %s | %s | %s | %s | %s |', $g['gate'], $g['what'], $g['value'], $g['threshold'], $g['fired'] === null ? 'n/a' : ($g['fired'] ? '**YES**' : 'no'));
        }

        return implode("\n", $lines) . "\n";
    }
}
