<?php

declare(strict_types=1);

/*
 * Scale benchmark of the record linkage on the generator's data (spec .superpowers/v099/spec-scale-1.1.3.md). A dev tool: it changes nothing
 * for an install without a linkage profile, and refuses any database whose name does not start with fz_scale or lk_.
 *
 *   php tools/linkage/scale-bench.php --rows=1000000 [--profile=person|company|both] [--steps=gen,verify,index,lookup,train,dedupe,writes,doctor,lookup_trigram]
 *        [--seed=42] [--docker=fz-scale-pg] [--dsn=<pdo dsn>] [--out=build/scale/<rows>.json] [--markdown=<file>] [--resume] [--cleanup]
 *
 * The throwaway container is started by hand (see tools/linkage/README.md: named volume, no bind mount); --docker names it (psql runs inside,
 * the tool copies tools/linkage into it with `docker cp`). Every step writes its result into the JSON when it ends; --resume skips the steps
 * already there. Long steps run as child processes of this script (`--child=<step>`), polled every few seconds for the container and process
 * memory and the run-table sizes. entity_id (the truth) is read only by the measurements, never by the library.
 */

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/ScaleReport.php';
require __DIR__ . '/Sampler.php';
require __DIR__ . '/scale-bootstrap.php';

use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\DedupeSchema;
use Fuzzphony\RecordLinkage\Doctor\LinkageDoctor;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\InMemoryWeights;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Fuzzphony\Tools\Linkage\Sampler;
use Fuzzphony\Tools\Linkage\ScaleReport;

$o = getopt('', ['rows:', 'profile:', 'steps:', 'seed:', 'docker:', 'dsn:', 'out:', 'markdown:', 'resume', 'cleanup', 'child:', 'out-dir:', 'trigram', 'probes:']);
$opt = static fn(string $name, string $default): string => isset($o[$name]) && is_string($o[$name]) ? $o[$name] : $default;
$envDsn = getenv('FUZZPHONY_LINKAGE_DSN');
$dsn = $opt('dsn', is_string($envDsn) && $envDsn !== '' ? $envDsn : 'pgsql:host=127.0.0.1;port=55440;dbname=fz_scale;user=postgres;password=pw');
ScaleReport::guardDsn($dsn);
putenv('FUZZPHONY_LINKAGE_DSN=' . $dsn); // the lookup-bench child reads its DSN from the environment
$rows = (int) $opt('rows', '1000000');
$outDir = $opt('out-dir', __DIR__ . '/../../build/scale');
$profileOpt = $opt('profile', 'both');
$profiles = $profileOpt === 'both' ? ['person', 'company'] : [$profileOpt];
$tables = ['person' => 'lk_person', 'company' => 'lk_company'];
$indexOf = ['person' => 'lk_people', 'company' => 'lk_companies'];

if (isset($o['child']) && is_string($o['child'])) {
    ini_set('memory_limit', '6G');
    $result = child($o['child'], $dsn, $opt('profile', 'person'), $outDir, isset($o['trigram']), isset($o['resume']));
    $result['php_peak_mb'] = round(memory_get_peak_usage(true) / 1048576);
    fwrite(STDOUT, 'RESULT:' . json_encode($result, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION) . "\n");
    exit(0);
}
orchestrate();

// ================================================================================================================================
// parent: steps, counters, polling
// ================================================================================================================================

function logLine(string $text): void
{
    fwrite(STDERR, sprintf("[%s] %s\n", date('H:i:s'), $text));
}

/** @return array<string, int|float> */
function counters(PDO $pdo): array
{
    $c = ['wal_bytes' => (float) $pdo->query("SELECT pg_wal_lsn_diff(pg_current_wal_lsn(), '0/0')")->fetchColumn()];
    $t = $pdo->query('SELECT temp_files, temp_bytes FROM pg_stat_database WHERE datname = current_database()')->fetch(PDO::FETCH_ASSOC);
    $c['temp_files'] = is_array($t) ? (int) $t['temp_files'] : 0;
    $c['temp_bytes'] = is_array($t) ? (float) $t['temp_bytes'] : 0.0;
    try {
        $k = $pdo->query('SELECT num_timed, num_requested FROM pg_stat_checkpointer')->fetch(PDO::FETCH_ASSOC);
        $c['checkpoints_timed'] = is_array($k) ? (int) $k['num_timed'] : 0;
        $c['checkpoints_requested'] = is_array($k) ? (int) $k['num_requested'] : 0;
    } catch (PDOException) {
        $k = $pdo->query('SELECT checkpoints_timed, checkpoints_req FROM pg_stat_bgwriter')->fetch(PDO::FETCH_ASSOC);
        $c['checkpoints_timed'] = is_array($k) ? (int) $k['checkpoints_timed'] : 0;
        $c['checkpoints_requested'] = is_array($k) ? (int) $k['checkpoints_req'] : 0;
    }

    return $c;
}

/**
 * Runs a command with stdout/stderr in files, polls it (sampler probes, an optional hook) and returns its exit code and stdout.
 *
 * @param list<string>                                  $cmd
 * @param array<string, callable(): (float|int|null)>   $probes
 *
 * @return array{code: int, stdout: string, seconds: float, max: array<string, float>}
 */
function runProcess(array $cmd, string $name, string $outDir, array $probes = [], ?callable $hook = null, ?string $cwd = null): array
{
    @mkdir($outDir, 0o777, true);
    $stdout = $outDir . '/' . $name . '.out';
    $stderr = $outDir . '/' . $name . '.err';
    $started = microtime(true);
    $proc = proc_open($cmd, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, $cwd);
    if (!is_resource($proc)) {
        throw new RuntimeException('Cannot start ' . $cmd[0]);
    }
    $pid = proc_get_status($proc)['pid'];
    $probes['child_mb'] = static fn(): ?float => processMb($pid);
    $sampler = new Sampler($probes, 5.0, static fn(): float => microtime(true));
    $lastLog = $started;
    $code = -1;
    while (true) {
        $status = proc_get_status($proc);
        $sampler->tick();
        if ($hook !== null) {
            $hook();
        }
        if (!$status['running']) {
            $code = $status['exitcode'];
            break;
        }
        if (microtime(true) - $lastLog >= 60) {
            $lastLog = microtime(true);
            $lines = is_file($stderr) ? (file($stderr, \FILE_IGNORE_NEW_LINES) ?: []) : [];
            $tail = $lines === [] ? '' : trim($lines[count($lines) - 1]);
            logLine(sprintf('%s running %.0f s, child %.0f MB, container %.0f MB | %s', $name, $lastLog - $started, $sampler->max()['child_mb'] ?? 0, $sampler->max()['pg_rss_mb'] ?? 0, mb_substr($tail, 0, 100)));
        }
        usleep(500_000);
    }
    proc_close($proc);

    return ['code' => $code, 'stdout' => (string) @file_get_contents($stdout), 'seconds' => round(microtime(true) - $started, 2), 'max' => $sampler->max()];
}

function processMb(int $pid): ?float
{
    if (PHP_OS_FAMILY === 'Windows') {
        $out = (string) shell_exec(sprintf('tasklist /FI "PID eq %d" /NH /FO CSV 2>NUL', $pid));
        if (preg_match('/"([^"]+?)\s*K"\s*$/m', $out, $m) === 1) {
            return (float) preg_replace('/\D/', '', $m[1]) / 1024;
        }

        return null;
    }
    $status = @file_get_contents('/proc/' . $pid . '/status');

    return $status !== false && preg_match('/VmHWM:\s+(\d+) kB/', $status, $m) === 1 ? (float) $m[1] / 1024 : null;
}

function dockerRssMb(string $container): ?float
{
    $out = trim((string) shell_exec('docker stats --no-stream --format "{{.MemUsage}}" ' . escapeshellarg($container) . ' 2>&1'));

    return $out === '' ? null : ScaleReport::dockerMemMb($out);
}

function orchestrate(): void
{
    global $o, $opt, $dsn, $rows, $outDir, $profiles, $tables, $indexOf;
    $container = $opt('docker', 'fz-scale-pg');
    $out = $opt('out', $outDir . '/' . $rows . '.json');
    $all = ['gen', 'verify', 'index', 'lookup', 'train', 'dedupe', 'writes', 'doctor', 'lookup_trigram'];
    $wanted = array_values(array_filter(array_map('trim', explode(',', $opt('steps', implode(',', $all)))), static fn(string $s): bool => $s !== ''));
    $pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET lock_timeout = '2s'"); // the pollers must never wait behind the run's TRUNCATE / DDL locks
    $data = ScaleReport::load($out);
    $resume = isset($o['resume']);
    $probes = ['pg_rss_mb' => static fn(): ?float => dockerRssMb($container)];
    $self = static fn(string $child, string $profile, string ...$extra): array => [PHP_BINARY, __FILE__, '--child=' . $child, '--profile=' . $profile, '--dsn=' . $dsn, '--out-dir=' . $outDir, ...$extra];
    $psql = static fn(string ...$args): array => ['docker', 'exec', '-w', '/tmp/lk', $container, 'psql', '-U', 'postgres', '-d', 'fz_scale', '-q', '-v', 'ON_ERROR_STOP=1', ...$args];

    $step = function (string $name, callable $fn) use (&$data, $out, $pdo, $resume): void {
        if ($resume && ScaleReport::hasStep($data, $name)) {
            logLine("skip $name (already in the result file)");

            return;
        }
        logLine("== $name");
        $before = counters($pdo);
        $started = microtime(true);
        try {
            $record = $fn();
        } catch (Throwable $e) {
            $data['notes'][] = sprintf('step %s failed: %s', $name, $e->getMessage());
            ScaleReport::save($out, $data);
            logLine("FAILED $name: " . $e->getMessage());

            return;
        }
        $d = ScaleReport::diff($before, counters($pdo));
        $record['seconds'] ??= round(microtime(true) - $started, 2);
        $record += ['wal_mb' => round($d['wal_bytes'] / 1048576, 1), 'temp_mb' => round($d['temp_bytes'] / 1048576, 1), 'temp_files' => (int) $d['temp_files'], 'checkpoints_timed' => (int) $d['checkpoints_timed'], 'checkpoints_requested' => (int) $d['checkpoints_requested']];
        if (is_array($record['data'] ?? null)) {
            $record['data']['temp_mb'] = $record['temp_mb'];
            $record['data']['wal_mb'] = $record['wal_mb'];
        }
        $data = ScaleReport::withStep($data, $name, $record);
        $data['verdicts'] = ScaleReport::gates($data);
        ScaleReport::save($out, $data);
        logLine(sprintf('done %s in %.0f s (WAL %.0f MB, temp %.0f MB)', $name, $record['seconds'], $record['wal_mb'], $record['temp_mb']));
    };
    $child = static function (string $child, string $profile, array $probes, ?callable $hook = null, string ...$extra) use ($self, $outDir): array {
        $r = runProcess($self($child, $profile, ...$extra), $child . '-' . $profile, $outDir, $probes, $hook);
        $line = array_values(array_filter(explode("\n", $r['stdout']), static fn(string $l): bool => str_starts_with($l, 'RESULT:')));
        if ($r['code'] !== 0 || $line === []) {
            throw new RuntimeException(sprintf('child %s %s exited %d (see %s/%s-%s.err)', $child, $profile, $r['code'], $outDir, $child, $profile));
        }
        $data = json_decode(substr($line[count($line) - 1], 7), true, 512, \JSON_THROW_ON_ERROR);

        return ['data' => $data, 'seconds' => $r['seconds'], 'php_peak_mb' => $data['php_peak_mb'] ?? null, 'child_ws_max_mb' => round($r['max']['child_mb'] ?? 0), 'pg_rss_max_mb' => round($r['max']['pg_rss_mb'] ?? 0), 'sampled' => $r['max']];
    };

    if (($data['meta'] ?? []) === []) {
        $data['meta'] = meta($pdo, $container, $rows, (int) $opt('seed', '42'));
        ScaleReport::save($out, $data);
    }

    foreach ($wanted as $name) {
        switch ($name) {
            case 'gen':
                $step('gen', static function () use ($container, $rows, $opt, $psql, $outDir, $pdo, $probes): array {
                    shell_exec('docker exec ' . escapeshellarg($container) . ' rm -rf /tmp/lk');
                    shell_exec('docker cp ' . escapeshellarg(__DIR__) . ' ' . escapeshellarg($container . ':/tmp/lk'));
                    $r = runProcess($psql('-v', 'rows=' . $rows, '-v', 'seed=' . $opt('seed', '42'), '-v', 'scale=1', '-f', 'generate.sql'), 'gen', $outDir, $probes);
                    if ($r['code'] !== 0) {
                        throw new RuntimeException('generate.sql failed (see ' . $outDir . '/gen.err)');
                    }
                    $skew = $pdo->query('SELECT kind, key, n, share FROM lk_scale_stats ORDER BY kind, n DESC')->fetchAll(PDO::FETCH_ASSOC);
                    $size = static fn(string $t): float => round((float) $pdo->query("SELECT pg_total_relation_size('$t')")->fetchColumn() / 1048576, 1);

                    return ['seconds' => $r['seconds'], 'pg_rss_max_mb' => round($r['max']['pg_rss_mb'] ?? 0), 'data' => ['rows' => $rows, 'person_rows' => (int) $pdo->query('SELECT count(*) FROM lk_person')->fetchColumn(), 'company_rows' => (int) $pdo->query('SELECT count(*) FROM lk_company')->fetchColumn(), 'person_mb' => $size('lk_person'), 'company_mb' => $size('lk_company'), 'skew' => $skew]];
                });
                break;
            case 'verify':
                $step('verify', static function () use ($rows, $opt, $psql, $outDir, $dsn): array {
                    $r = runProcess($psql('-v', 'rows=' . $rows, '-v', 'seed=' . $opt('seed', '42'), '-v', 'scale=1', '-f', 'verify.sql'), 'verify', $outDir);
                    $ids = runProcess([PHP_BINARY, __DIR__ . '/verify-ids.php', $dsn], 'verify-ids', $outDir);
                    $text = $r['stdout'];

                    return ['seconds' => $r['seconds'] + $ids['seconds'], 'data' => ['sql_exit' => $r['code'], 'determinism_failed' => str_contains($text, 'DETERMINISM FAILED'), 'rates_to_check' => substr_count($text, 'CHECK'), 'ids_ok' => str_contains($ids['stdout'], "OK\n") && !str_contains($ids['stdout'], 'FAILED')]];
                });
                break;
            case 'index':
                $step('index', static fn(): array => $child('index', 'both', $probes));
                break;
            case 'lookup':
            case 'lookup_trigram':
                $trigram = $name === 'lookup_trigram';
                if ($trigram) {
                    $step('index_trigram', static fn(): array => $child('index', 'both', $probes, null, '--trigram'));
                }
                foreach ($profiles as $p) {
                    $step($name . '.' . $p, static function () use ($pdo, $p, $tables, $outDir, $trigram, $opt, $probes): array {
                        $common = (string) $pdo->query(sprintf('SELECT name FROM %s GROUP BY name ORDER BY count(*) DESC, name LIMIT 1', $tables[$p]))->fetchColumn();
                        $args = [PHP_BINARY, __DIR__ . '/lookup-bench.php', '--profile=' . $p, '--probes=' . $opt('probes', '2000'), '--frequent=200', '--explain', '--explain-name=' . $common, ...($trigram ? ['--trigram'] : [])];
                        $r = runProcess($args, ($trigram ? 'lookup_trigram-' : 'lookup-') . $p, $outDir, $probes);
                        $parsed = ScaleReport::parseLookup($r['stdout']);
                        if ($r['code'] !== 0 || !isset($parsed['p95'])) {
                            throw new RuntimeException('lookup-bench failed (see ' . $outDir . '/lookup-' . $p . '.err)');
                        }
                        preg_match('/EXPLAIN .*?\n(.*?)Seq Scan on the sidecar/s', $r['stdout'], $m);
                        $plan = array_map('trim', explode("\n", trim($m[1] ?? '')));
                        $parsed['common_probe'] = $common;
                        $parsed['plan_nodes'] = array_values(array_filter($plan, static fn(string $l): bool => preg_match('/Scan|Bitmap|Planning Time|Execution Time|Buffers:/', $l) === 1));
                        $parsed['plan_head'] = array_slice($plan, 0, 40);

                        return ['seconds' => $r['seconds'], 'pg_rss_max_mb' => round($r['max']['pg_rss_mb'] ?? 0), 'data' => $parsed];
                    });
                }
                break;
            case 'train':
                foreach ($profiles as $p) {
                    $step('train.' . $p, static fn(): array => $child('train', $p, $probes));
                }
                break;
            case 'dedupe':
                foreach ($profiles as $p) {
                    $step('dedupe.' . $p, static function () use ($child, $p, $probes, $pdo, $resume): array {
                        $blocks = null;
                        $hook = static function () use ($pdo, &$blocks): void {
                            $blocks ??= captureBlocks($pdo, $p);
                        };
                        $sizes = static fn(string $re): ?float => runTableMb($pdo, $re);
                        $r = $child('dedupe', $p, $probes + ['keys_mb' => static fn(): ?float => $sizes('lk_' . $p . '__keys_[0-9]+$'), 'cand_mb' => static fn(): ?float => $sizes('lk_' . $p . '__cand_[0-9]+$')], $hook, ...($resume ? ['--resume'] : []));
                        $r['data']['blocks'] = $blocks ?? ['note' => 'keys table not seen by the poller (phase too short)'];
                        $r['data']['keys_mb'] = round($r['sampled']['keys_mb'] ?? 0, 1);
                        $r['data']['cand_mb'] = round($r['sampled']['cand_mb'] ?? 0, 1);
                        $r['data']['pg_rss_max_mb'] = $r['pg_rss_max_mb'];
                        $r['data']['child_ws_max_mb'] = $r['child_ws_max_mb'];
                        unset($r['sampled']);

                        return $r;
                    });
                    // the dedupe step's own wal/temp go to the step record; the source table size is in the data for gate G11
                }
                break;
            case 'writes':
                $step('writes', static fn(): array => $child('writes', 'person', $probes));
                break;
            case 'doctor':
                $step('doctor', static fn(): array => $child('doctor', 'both', $probes));
                break;
            default:
                logLine("unknown step $name");
        }
    }
    $data['verdicts'] = ScaleReport::gates($data);
    ScaleReport::save($out, $data);
    $md = $opt('markdown', preg_replace('/\.json$/', '.md', $out) ?? $out . '.md');
    file_put_contents($md, "# Scale benchmark, $rows rows\n\n" . ScaleReport::markdown($data));
    logLine("result: $out and $md");
    $stop = sprintf('docker rm -fv %s && docker volume rm fz-scale-pgdata', $container);
    if (isset($o['cleanup'])) {
        shell_exec($stop);
        logLine('removed: ' . $stop);
    } else {
        logLine('cleanup when done: ' . $stop);
    }
}

function runTableMb(PDO $pdo, string $regex): ?float
{
    $s = $pdo->prepare("SELECT sum(pg_total_relation_size(c.oid)) FROM pg_class c WHERE c.relkind = 'r' AND c.relname ~ :re");
    $s->execute(['re' => $regex]);
    $v = $s->fetchColumn();

    return $v === null || $v === false ? null : (float) $v / 1048576;
}

/** Block statistics of the key table, taken once while the dedupe run holds it (it is dropped at the end of the run). */
function captureBlocks(PDO $pdo, string $profile): ?array
{
    $t = $pdo->query("SELECT c.relname FROM pg_class c WHERE c.relkind = 'r' AND c.relname ~ 'lk_{$profile}__keys_[0-9]+$' AND EXISTS (SELECT 1 FROM pg_class i WHERE i.relkind = 'i' AND i.relname = c.relname || '_k') ORDER BY c.relname LIMIT 1")->fetchColumn();
    if (!is_string($t)) {
        return null;
    }
    try {
        $sql = sprintf(<<<'SQL'
            WITH sizes AS (SELECT kind, key, count(*) AS n FROM %1$s GROUP BY kind, key HAVING count(*) >= 2),
                 pr AS (SELECT kind, key, n, n * (n - 1) / 2 AS pairs FROM sizes),
                 top AS (SELECT kind, key, n, pairs FROM pr ORDER BY pairs DESC LIMIT 20)
            SELECT (SELECT coalesce(max(pairs), 0) FROM pr) AS max_pairs, (SELECT coalesce(sum(pairs), 0) FROM pr) AS all_pairs,
                   (SELECT coalesce(sum(pairs), 0) FROM (SELECT pairs FROM pr ORDER BY pairs DESC LIMIT 1) x) AS top1,
                   (SELECT coalesce(sum(pairs), 0) FROM (SELECT pairs FROM pr ORDER BY pairs DESC LIMIT 10) x) AS top10,
                   (SELECT coalesce(sum(pairs), 0) FROM (SELECT pairs FROM pr ORDER BY pairs DESC LIMIT 100) x) AS top100,
                   (SELECT count(*) FROM pr WHERE n > 500) AS blocks_over_cap,
                   (SELECT json_agg(json_build_object('kind', kind, 'key', left(key, 40), 'n', n, 'pairs', pairs, 'over_cap', n > 500)) FROM top) AS top20,
                   (SELECT json_object_agg(kind, k) FROM (SELECT kind, count(*) AS k FROM %1$s GROUP BY kind) q) AS keys_per_kind
            SQL, $t);
        $r = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return null; // the run dropped the table under us
    }
    $all = max(1.0, (float) $r['all_pairs']);

    return [
        'table' => $t, 'max_pairs' => (int) $r['max_pairs'], 'all_pairs_upper_bound' => (int) $r['all_pairs'], 'top1_share' => round((float) $r['top1'] / $all, 4), 'top10_share' => round((float) $r['top10'] / $all, 4), 'top100_share' => round((float) $r['top100'] / $all, 4),
        'blocks_over_cap' => (int) $r['blocks_over_cap'], 'top20' => json_decode((string) $r['top20'], true), 'keys_per_kind' => json_decode((string) $r['keys_per_kind'], true),
    ];
}

/** @return array<string, mixed> */
function meta(PDO $pdo, string $container, int $rows, int $seed): array
{
    $settings = [];
    foreach ($pdo->query("SELECT name, setting, unit FROM pg_settings WHERE name IN ('shared_buffers','effective_cache_size','work_mem','maintenance_work_mem','max_wal_size','min_wal_size','checkpoint_timeout','wal_compression','synchronous_commit','fsync','autovacuum','jit','max_parallel_workers_per_gather','wal_level','track_io_timing','log_temp_files','random_page_cost')")->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $settings[$s['name']] = $s['setting'] . ($s['unit'] ?? '');
    }
    $git = trim((string) shell_exec('git -C ' . escapeshellarg(__DIR__) . ' rev-parse --short HEAD 2>&1'));

    return [
        'date' => date('c'), 'git' => $git, 'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY, 'rows' => $rows, 'seed' => $seed,
        'postgres' => (string) $pdo->query('SHOW server_version')->fetchColumn(), 'pg_settings' => $settings,
        'docker_info' => trim((string) shell_exec('docker info --format "mem={{.MemTotal}} cpus={{.NCPU}} {{.ServerVersion}}" 2>&1')),
        'docker_df' => trim((string) shell_exec('docker system df 2>&1')),
        'container_df' => trim((string) shell_exec('docker exec ' . escapeshellarg($container) . ' df -h /var/lib/postgresql/data 2>&1')),
        'machine' => 'single run, shared machine (the owner uses it meanwhile)',
        'notes' => 'synthetic data, defaults of lk_corruption_rates; chunked generation not used at 1M; cold-cache runs not done',
    ];
}

// ================================================================================================================================
// children
// ================================================================================================================================

/** @return array<string, mixed> */
function child(string $step, string $dsn, string $profile, string $outDir, bool $trigram, bool $resume): array
{
    $b = scale_bootstrap($dsn, $trigram, $step === 'writes');
    /** @var PDO $pdo */
    $pdo = $b['pdo'];
    $fuzzphony = $b['fuzzphony'];
    $connection = $b['connection'];
    $names = $b['names'];
    $mb = static fn(string|int|float|false|null $bytes): float => round((float) $bytes / 1048576, 1);
    $q = static fn(string $sql): mixed => $pdo->query($sql)->fetchColumn();
    $time = static function (callable $fn): array {
        $t = microtime(true);
        $r = $fn();

        return [round(microtime(true) - $t, 2), $r];
    };
    if (in_array($step, ['train', 'dedupe'], true)) {
        DedupeSchema::plan($names, $b['registry'], $fuzzphony)->apply($connection);
    }
    switch ($step) {
        case 'index':
            $data = [];
            [$data['schema_apply_s']] = $time(static fn() => $fuzzphony->schema()->apply($connection));
            $data['reindex_s'] = 0.0;
            foreach (['lk_people', 'lk_companies'] as $name) {
                if ($trigram) {
                    continue;
                }
                [$data['reindex_' . $name . '_s']] = $time(static fn() => $fuzzphony->reindex($name));
                $data['reindex_s'] += $data['reindex_' . $name . '_s'];
            }
            [$data['analyze_s']] = $time(static fn() => $connection->execute('ANALYZE'));
            foreach (['lk_people', 'lk_companies'] as $name) {
                $side = $names->sidecar($fuzzphony->definition($name));
                $data['sidecar'][$name] = ['table_mb' => $mb($q("SELECT pg_table_size('$side')")), 'indexes_mb' => $mb($q("SELECT pg_indexes_size('$side')")), 'rows' => (int) $q("SELECT count(*) FROM $side")];
                foreach ($pdo->query("SELECT indexrelid::regclass::text AS n, pg_relation_size(indexrelid) AS s FROM pg_index WHERE indrelid = '$side'::regclass")->fetchAll(PDO::FETCH_ASSOC) as $i) {
                    $data['sidecar'][$name]['index_mb'][(string) $i['n']] = $mb($i['s']);
                }
            }

            return $data;
        case 'train':
            $definition = $b['registry']->get($profile);
            $opts = new TrainOptions(sample: 20000, randomPairs: 200000);
            $hashes = [];
            $seconds = [];
            $result = null;
            for ($i = 0; $i < 2; ++$i) {
                [$s, $result] = $time(static fn() => (new Trainer($fuzzphony, $connection, $b['registry']))->train($profile, null, $opts));
                $seconds[] = $s;
                $hashes[] = sha1(json_encode(WeightsStore::encode($result->model, $result->hashes), \JSON_THROW_ON_ERROR));
            }
            assert($result !== null);
            @mkdir($outDir, 0o777, true);
            file_put_contents($outDir . '/weights.' . $profile . '.json', json_encode(WeightsStore::encode($result->model, $result->hashes), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));

            return ['profile' => $profile, 'train_seconds' => $seconds, 'rows' => $result->rows, 'weights_hash' => $hashes[0], 'deterministic' => $hashes[0] === $hashes[1], 'healthy' => $result->healthy(), 'stats' => $result->stats, 'note' => 'sampling and EM are not timed apart (no hook in Trainer)'];
        case 'dedupe':
            $definition = $b['registry']->get($profile);
            $file = $outDir . '/weights.' . $profile . '.json';
            $model = is_file($file) ? WeightsStore::decode(1, (string) file_get_contents($file))->model : throw new RuntimeException('run the train step first: ' . $file);
            $weights = (new InMemoryWeights())->set($profile, null, new Weights(1, $model));
            $table = ['person' => 'lk_person', 'company' => 'lk_company'][$profile];
            $run = (new DedupeRun($fuzzphony, $connection, $b['registry'], $weights))->run($profile, null, new DedupeOptions(batch: 20000, resume: $resume, restart: !$resume));
            $s = $run->stats;
            $clusters = $names->linkageDedupe($profile, 'clusters');
            $cap = 50;
            $m = $pdo->query(sprintf(<<<'SQL'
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
                SQL, $table, $clusters, $cap))->fetch(PDO::FETCH_ASSOC);
            $total = Coerce::int($m['total']);
            $p = Coerce::float($m['correct']) / max(1.0, Coerce::float($m['predicted']));
            $r = Coerce::float($m['correct']) / max(1.0, Coerce::float($m['truth']));
            $b3p = Coerce::float($m['b3p']) / $total;
            $b3r = Coerce::float($m['b3r']) / $total;
            $tableMb = [];
            foreach (['pairs', 'clusters', 'clusters_next', 'review', 'decisions', 'cluster_ids'] as $obj) {
                $tableMb[$obj] = $mb($q(sprintf("SELECT coalesce(pg_total_relation_size(to_regclass('%s')), 0)", $names->linkageDedupe($profile, $obj))));
            }
            $sec = is_array($s['seconds'] ?? null) ? $s['seconds'] : [];
            $scored = Coerce::int($s['pairs_stored'] ?? 0);

            return [
                'profile' => $profile, 'rows' => $total, 'seconds' => $sec, 'candidates' => Coerce::int($s['candidates'] ?? 0), 'keys' => Coerce::int($s['keys'] ?? 0), 'pairs_stored' => $scored,
                'pairs_per_s' => round(Coerce::int($s['candidates'] ?? 0) / max(0.001, Coerce::float($sec['score'] ?? 0)), 1), 'edges' => Coerce::int($s['edges'] ?? 0), 'vetoes' => Coerce::int($s['vetoes'] ?? 0), 'review' => Coerce::int($s['review'] ?? 0),
                'giant_blocks' => Coerce::int($s['giant_blocks'] ?? 0), 'giant_blocks_skipped' => Coerce::int($s['giant_blocks_skipped'] ?? 0), 'clusters' => Coerce::int($s['clusters'] ?? 0), 'largest_cluster' => Coerce::int($s['largest_cluster'] ?? 0),
                'giant_clusters' => Coerce::int($m['giant']), 'cluster_hist' => ScaleReport::histogram(array_map(intval(...), json_decode(Coerce::str($m['sizes']), true) ?: []), $cap), 'truth_hist' => ScaleReport::histogram(array_map(intval(...), json_decode(Coerce::str($m['truth_sizes']), true) ?: []), $cap),
                'pairwise' => ['precision' => round(100 * $p, 2), 'recall' => round(100 * $r, 2), 'f1' => round(200 * $p * $r / max(1e-9, $p + $r), 2)], 'bcubed' => ['precision' => round(100 * $b3p, 2), 'recall' => round(100 * $b3r, 2), 'f1' => round(200 * $b3p * $b3r / max(1e-9, $b3p + $b3r), 2)],
                'tables_mb' => $tableMb, 'source_mb' => $mb($q("SELECT pg_total_relation_size('$table')")), 'ledger_stats' => $s,
            ];
        case 'writes':
            return writes($b, $mb, $q);
        case 'doctor':
            $data = ['plain_s' => 0.0, 'deep_s' => 0.0, 'per_index' => []];
            $linkage = new LinkageDoctor($fuzzphony, $b['registry'], $connection, $names);
            foreach (['lk_people', 'lk_companies'] as $name) {
                $index = $fuzzphony->definition($name);
                [$plain] = $time(static fn() => $fuzzphony->inspect($name, new InspectOptions()));
                [$deep] = $time(static fn() => $fuzzphony->inspect($name, new InspectOptions(deep: true)));
                [$link] = $time(static fn() => $linkage->checks($index));
                $explain = array_map(static fn(array $r): string => (string) reset($r), $pdo->query(sprintf('EXPLAIN (ANALYZE, BUFFERS) SELECT count(*) FROM %s AS s WHERE NOT EXISTS (SELECT 1 FROM (%s) AS doc WHERE doc.fz_id = s.id)', $names->sidecar($index), DocumentSql::select($index)))->fetchAll(PDO::FETCH_NUM));
                $data['per_index'][$name] = ['plain_s' => $plain, 'deep_s' => $deep, 'linkage_checks_s' => $link, 'orphan_plan' => array_values(array_filter(array_map('trim', $explain), static fn(string $l): bool => preg_match('/Join|Scan|Anti|Hash|Loop|Execution Time|Planning Time/', $l) === 1))];
                $data['plain_s'] = max($data['plain_s'], $plain);
                $data['deep_s'] = max($data['deep_s'], $deep);
            }

            return $data;
    }
    throw new RuntimeException('unknown child step ' . $step);
}

/**
 * Write cost of the trigger path: a 1M-row-class copy with the trigger-synced index (lk_person_w) against the same table without any index
 * (lk_person_c). The two differ only by the sidecar and the trigger (asserted below).
 *
 * @param array<string, mixed> $b
 *
 * @return array<string, mixed>
 */
function writes(array $b, callable $mb, callable $q): array
{
    /** @var PDO $pdo */
    $pdo = $b['pdo'];
    $fuzzphony = $b['fuzzphony'];
    $names = $b['names'];
    $copy = "SELECT id, name, birth_name, mother_name, birth_place, birth_date, regexp_replace(coalesce(tax_id, ''), '[^0-9]', '', 'g') AS tax_id, ''::text AS note FROM lk_person";
    $data = [];
    $started = microtime(true);
    foreach (['lk_person_w', 'lk_person_c'] as $t) {
        $pdo->exec("DROP TABLE IF EXISTS $t CASCADE");
        $pdo->exec("CREATE TABLE $t AS $copy");
        $pdo->exec("ALTER TABLE $t ADD PRIMARY KEY (id)");
    }
    $pdo->exec('ANALYZE lk_person_c');
    $fuzzphony->schema()->apply($b['connection']);
    $fuzzphony->reindex('lk_people_w');
    $pdo->exec('ANALYZE lk_person_w');
    $data['setup_s'] = round(microtime(true) - $started, 1);
    $cols = static fn(string $t): string => (string) $pdo->query("SELECT string_agg(column_name || ':' || data_type, ',' ORDER BY ordinal_position) FROM information_schema.columns WHERE table_name = '$t'")->fetchColumn();
    $data['same_columns'] = $cols('lk_person_w') === $cols('lk_person_c');
    $data['triggers'] = ['test' => (int) $q("SELECT count(*) FROM pg_trigger WHERE tgrelid = 'lk_person_w'::regclass AND NOT tgisinternal"), 'control' => (int) $q("SELECT count(*) FROM pg_trigger WHERE tgrelid = 'lk_person_c'::regclass AND NOT tgisinternal")];
    if (!$data['same_columns'] || $data['triggers']['test'] < 1 || $data['triggers']['control'] !== 0) {
        throw new RuntimeException('the test and control tables must differ only by the trigger: ' . json_encode($data));
    }
    $side = $names->sidecarName($fuzzphony->definition('lk_people_w'));
    $lsn = static fn(): float => (float) $q("SELECT pg_wal_lsn_diff(pg_current_wal_insert_lsn(), '0/0')");
    $sidecarStat = static function () use ($pdo, $side): array {
        $pdo->exec('SELECT pg_stat_clear_snapshot()');
        sleep(2);
        $r = $pdo->query("SELECT n_tup_ins, n_tup_upd, n_tup_del FROM pg_stat_user_tables WHERE relname = '$side'")->fetch(PDO::FETCH_ASSOC);

        return is_array($r) ? array_map('intval', $r) : ['n_tup_ins' => 0, 'n_tup_upd' => 0, 'n_tup_del' => 0];
    };
    $ids = array_map('intval', $pdo->query('SELECT id FROM lk_person_c WHERE id % 700 = 0 ORDER BY id LIMIT 1000')->fetchAll(PDO::FETCH_COLUMN));
    $single = static function (string $t, string $set) use ($pdo, $ids, $lsn, $sidecarStat): array {
        $stmt = $pdo->prepare("UPDATE $t SET $set WHERE id = :id");
        $before = $sidecarStat();
        $w0 = $lsn();
        $ms = [];
        foreach ($ids as $id) {
            $t0 = hrtime(true);
            $stmt->execute(['id' => $id]);
            $ms[] = (hrtime(true) - $t0) / 1e6;
        }
        $w = $lsn() - $w0;
        $after = $sidecarStat();
        sort($ms);

        return ['rows' => count($ids), 'p50_ms' => round(ScaleReport::percentile($ms, 0.5), 3), 'p95_ms' => round(ScaleReport::percentile($ms, 0.95), 3), 'wal_per_row' => round($w / max(1, count($ids))), 'sidecar_upd' => $after['n_tup_upd'] - $before['n_tup_upd'], 'sidecar_ins' => $after['n_tup_ins'] - $before['n_tup_ins']];
    };
    $suffix = static fn(string $col): string => "$col = $col || 'x'";
    foreach (['indexed' => $suffix('name'), 'nonindexed' => $suffix('note')] as $kind => $set) {
        $data[$kind] = $single('lk_person_w', $set);
        $data[$kind]['control'] = $single('lk_person_c', $set);
    }
    $bulk = static function (string $t) use ($pdo, $lsn, $sidecarStat): array {
        $before = $sidecarStat();
        $w0 = $lsn();
        $t0 = microtime(true);
        $n = $pdo->exec("UPDATE $t SET note = 'bulk' WHERE id % 100 = 0");
        $seconds = microtime(true) - $t0;
        $w = $lsn() - $w0;
        $after = $sidecarStat();

        return ['rows' => $n, 'seconds' => round($seconds, 3), 'wal' => round($w), 'wal_per_row' => round($w / max(1, (int) $n)), 'sidecar_upd' => $after['n_tup_upd'] - $before['n_tup_upd']];
    };
    $w = $bulk('lk_person_w');
    $c = $bulk('lk_person_c');
    $data['bulk'] = $w + ['control_seconds' => $c['seconds'], 'control_wal' => $c['wal'], 'control_wal_per_row' => $c['wal_per_row']];
    $insert = static function (string $t, int $offset) use ($pdo, $lsn, $sidecarStat): array {
        $before = $sidecarStat();
        $w0 = $lsn();
        $t0 = microtime(true);
        $pdo->exec("INSERT INTO $t SELECT id + $offset, name, birth_name, mother_name, birth_place, birth_date, tax_id, note FROM $t WHERE id % 700 = 1 LIMIT 1000");
        $seconds = microtime(true) - $t0;
        $w = $lsn() - $w0;
        $after = $sidecarStat();

        return ['seconds' => round($seconds, 3), 'wal' => round($w), 'sidecar_ins' => $after['n_tup_ins'] - $before['n_tup_ins']];
    };
    $data['insert1000'] = $insert('lk_person_w', 50_000_000) + ['control' => $insert('lk_person_c', 50_000_000)];
    $data['note'] = 'single-row updates are one transaction each; trigger sync (not queue) measured; sidecar counters from pg_stat_user_tables (2 s flush wait)';

    return $data;
}
