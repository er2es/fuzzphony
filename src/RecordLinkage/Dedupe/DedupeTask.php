<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Scoring\LevelCodec;
use Fuzzphony\RecordLinkage\Scoring\ScoringPolicy;
use Fuzzphony\RecordLinkage\Scoring\VerdictCode;
use Fuzzphony\RecordLinkage\Store\PgArray;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) One dedupe run of one profile and tenant: the phases of DedupeRun, their cursor and their stats. Built per call
 * of DedupeRun::run() (which holds the run's advisory lock).
 */
final class DedupeTask
{
    /** The minimum of compared fields present on both sides for a pair to be an edge (a row of empty fields never links two entities). */
    public const int MIN_PRESENT = 2;

    private readonly RunContext $x;

    /**
     * @param array<string, Working>    $comparators
     * @param \Closure(): Weights       $weights
     * @param (\Closure(string, int): void)|null $progress
     */
    public function __construct(
        Connection $connection,
        Names $names,
        ProfileDefinition $profile,
        Dedupe $dedupe,
        IndexDefinition $index,
        bool|int|float|string|null $tenant,
        string $tenantKey,
        LocalePack $pack,
        array $comparators,
        \Closure $weights,
        DedupeOptions $options,
        ?\Closure $progress,
        Pepper $pepper = new Pepper(),
    ) {
        $this->x = new RunContext($connection, $names, $profile, $dedupe, $index, $tenant, $tenantKey, $pack, $comparators, $weights, $options, $progress, $pepper);
    }

    public function execute(): DedupeResult
    {
        $ledger = new RunLedger($this->x);
        $ledger->open();
        try {
            foreach (['keys', 'pairs', 'score', 'cluster', 'swap'] as $phase) {
                if ($this->x->cursor['phase'] !== $phase) {
                    continue;
                }
                $started = hrtime(true);
                match ($phase) {
                    'keys' => $this->keys(),
                    'pairs' => $this->pairs(),
                    'score' => $this->score(),
                    'cluster' => $this->cluster(),
                    'swap' => $this->swap(),
                };
                $seconds = is_array($this->x->stats['seconds'] ?? null) ? $this->x->stats['seconds'] : [];
                $seconds[$phase] = round(Coerce::float($seconds[$phase] ?? 0.0) + (hrtime(true) - $started) / 1e9, 3);
                $this->x->stats['seconds'] = $seconds;
                $this->x->save();
            }
        } catch (\Throwable $e) {
            $ledger->failed($e);

            throw $e;
        }

        return new DedupeResult($this->x->profile->name, $this->x->tenantKey, $this->x->run, $this->x->options->dryRun ? 'dry_run' : 'done', $this->x->stats);
    }

    // ---------------------------------------------------------------------------------------------------------------------- K keys

    private function keys(): void
    {
        $keys = $this->x->t('keys_' . $this->x->run);
        $this->x->connection->execute(sprintf("CREATE UNLOGGED TABLE IF NOT EXISTS %s (tenant text NOT NULL DEFAULT '', kind smallint NOT NULL, key text NOT NULL, sub text NOT NULL, id %s NOT NULL)", $keys, $this->x->type));
        if ($this->x->cursor['last'] === null) {
            $this->x->connection->execute(sprintf('TRUNCATE %s', $keys));
            $this->x->cursor['rows'] = 0;
            $this->x->cursor['keys'] = 0;
        }
        $blockKeys = new BlockKeys($this->x->profile, $this->x->pack);
        while (true) {
            $params = ['e' => $this->x->tenantKey] + $this->x->erasureParams + $this->x->tenantParams('t');
            $after = '';
            if ($this->x->cursor['last'] !== null) {
                $after = sprintf(' AND s.id > CAST(:last AS %s)', $this->x->type);
                $params['last'] = Coerce::str($this->x->cursor['last']);
            }
            $rows = $this->x->connection->fetchAll(sprintf(
                'SELECT %s FROM %s s WHERE %s%s AND NOT EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s) ORDER BY s.id LIMIT %d',
                $this->x->select,
                $this->x->names->sidecar($this->x->index),
                $this->x->tenantWhere('s.', 't'),
                $after,
                $this->x->t('erased'),
                Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:e AS text)', 'CAST(s.id AS text)'),
                $this->x->options->batch,
            ), $params);
            if ($rows === []) {
                break;
            }
            $kinds = $texts = $subs = $ids = [];
            foreach ($rows as $row) {
                [$values, $alt] = $this->x->record($row, '');
                foreach ($blockKeys->of($values, $alt) as [$kind, $key, $sub]) {
                    $kinds[] = $kind;
                    $texts[] = $key;
                    $subs[] = $sub;
                    $ids[] = Coerce::str($row['k']);
                }
            }
            $this->x->cursor['last'] = Coerce::str($rows[count($rows) - 1]['k']);
            $this->x->cursor['rows'] = Coerce::int($this->x->cursor['rows']) + count($rows);
            $this->x->cursor['keys'] = Coerce::int($this->x->cursor['keys']) + count($ids);
            $this->x->connection->transactional(function (Connection $c) use ($keys, $kinds, $texts, $subs, $ids): void {
                if ($ids !== []) {
                    $c->execute(
                        sprintf('INSERT INTO %s (tenant, kind, key, sub, id) SELECT :t, x.k, x.y, x.s, CAST(x.i AS %s) FROM unnest(CAST(:k AS smallint[]), CAST(:y AS text[]), CAST(:s AS text[]), CAST(:i AS text[])) AS x(k, y, s, i)', $keys, $this->x->type),
                        ['t' => $this->x->tenantKey, 'k' => PgArray::of($kinds), 'y' => PgArray::of($texts), 's' => PgArray::of($subs), 'i' => PgArray::of($ids)],
                    );
                }
                $this->x->saveCursor($c);
            });
            $this->x->tick('keys', Coerce::int($this->x->cursor['rows']));
        }
        $this->x->connection->execute(sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (kind, key, sub)', $this->x->names->linkageDedupeName($this->x->profile->name, 'keys_' . $this->x->run . '_k'), $keys));
        $this->x->connection->execute(sprintf('ANALYZE %s', $keys));
        $this->x->stats['rows'] = $this->x->cursor['rows'];
        $this->x->stats['keys'] = $this->x->cursor['keys'];
        $this->x->cursor = ['phase' => 'pairs', 'rows' => $this->x->cursor['rows'], 'keys' => $this->x->cursor['keys'], 'rules' => $this->x->cursor['rules'] ?? null];
    }

    // --------------------------------------------------------------------------------------------------------------------- P pairs

    private function pairs(): void
    {
        $keys = $this->x->t('keys_' . $this->x->run);
        $cand = $this->x->t('cand_' . $this->x->run);
        $cap = $this->x->dedupe->blockCap;
        $this->x->connection->execute(sprintf("CREATE UNLOGGED TABLE IF NOT EXISTS %s (tenant text NOT NULL DEFAULT '', a %2\$s NOT NULL, b %2\$s NOT NULL, PRIMARY KEY (tenant, a, b))", $cand, $this->x->type));
        $this->x->connection->transactional(function (Connection $c) use ($keys, $cand, $cap): void {
            $c->execute("SET LOCAL work_mem = '256MB'");
            $c->execute('SET LOCAL statement_timeout = 0');
            $c->execute(sprintf('TRUNCATE %s', $cand));
            $c->execute(sprintf(
                <<<'SQL'
                    INSERT INTO %2$s (tenant, a, b)
                    WITH sizes AS (SELECT kind, key, count(*) AS n FROM %1$s GROUP BY kind, key HAVING count(*) >= 2),
                         subs AS (SELECT k.kind, k.key, k.sub FROM %1$s k JOIN sizes z ON z.kind = k.kind AND z.key = k.key
                                  WHERE z.n > %3$d AND k.sub <> '' GROUP BY k.kind, k.key, k.sub HAVING count(*) BETWEEN 2 AND %3$d)
                    SELECT :t, x.id, y.id FROM sizes z JOIN %1$s x ON x.kind = z.kind AND x.key = z.key
                      JOIN %1$s y ON y.kind = z.kind AND y.key = z.key AND x.id < y.id WHERE z.n <= %3$d
                    UNION
                    SELECT :u, x.id, y.id FROM subs z JOIN %1$s x ON x.kind = z.kind AND x.key = z.key AND x.sub = z.sub
                      JOIN %1$s y ON y.kind = z.kind AND y.key = z.key AND y.sub = z.sub AND x.id < y.id
                    SQL,
                $keys,
                $cand,
                $cap,
            ), ['t' => $this->x->tenantKey, 'u' => $this->x->tenantKey]);
        });
        $giant = $this->x->connection->fetchAll(sprintf(
            "SELECT count(DISTINCT (kind, key)) AS blocks, count(*) FILTER (WHERE n > %2\$d) AS skipped FROM (SELECT kind, key, sub, count(*) AS n FROM %1\$s k WHERE (kind, key) IN (SELECT kind, key FROM %1\$s GROUP BY kind, key HAVING count(*) > %2\$d) GROUP BY kind, key, sub) g",
            $keys,
            $cap,
        ))[0];
        $this->x->connection->execute(sprintf('ANALYZE %s', $cand));
        $this->x->cursor['cand'] = $this->x->count($cand);
        $this->x->stats['candidates'] = $this->x->cursor['cand'];
        $this->x->stats['giant_blocks'] = Coerce::int($giant['blocks']);
        $this->x->stats['giant_blocks_skipped'] = Coerce::int($giant['skipped']);
        $this->x->cursor['phase'] = 'score';
        $this->x->resetScoring();
    }

    // --------------------------------------------------------------------------------------------------------------------- S score

    private function score(): void
    {
        \assert($this->x->model !== null);
        $cand = $this->x->t('cand_' . $this->x->run);
        $pairs = $this->x->t('pairs');
        $thresholds = $this->x->profile->thresholds;
        $policy = new ScoringPolicy($this->x->profile, $this->x->model->model, $thresholds); // the same rules as a lookup: a cap / floor holds here too
        $codec = LevelCodec::of($this->x->comparators);
        $fields = $this->x->profile->fields();
        $veto = $this->x->t('veto_' . $this->x->run);
        // the vetoes (P < veto) are most of the scored pairs and only the few inside a component matter: an UNLOGGED table until clustering
        $this->x->connection->execute(sprintf("CREATE UNLOGGED TABLE IF NOT EXISTS %s (tenant text NOT NULL DEFAULT '', a %2\$s NOT NULL, b %2\$s NOT NULL, probability real NOT NULL, levels smallint[] NOT NULL)", $veto, $this->x->type));
        if ($this->x->cursor['at'] === null) {
            // a scoring batch commits with its cursor, so no pair of this run lies beyond it; a run restarted at this phase starts clean
            $this->x->connection->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $pairs), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            $this->x->connection->execute(sprintf('TRUNCATE %s', $veto));
        }
        while (true) {
            $params = ['t' => $this->x->tenantKey] + $this->x->tenantParams('x') + $this->x->tenantParams('y');
            $after = '';
            if (is_array($this->x->cursor['at'])) {
                $after = sprintf(' AND (a, b) > (CAST(:la AS %1$s), CAST(:lb AS %1$s))', $this->x->type);
                $params['la'] = Coerce::str($this->x->cursor['at'][0]);
                $params['lb'] = Coerce::str($this->x->cursor['at'][1]);
            }
            $rows = $this->x->connection->fetchAll(sprintf(
                'SELECT CAST(c.a AS text) AS ka, CAST(c.b AS text) AS kb, x.*, y.* FROM (SELECT a, b FROM %s WHERE tenant = :t%s ORDER BY a, b LIMIT %d) c LEFT JOIN LATERAL (%s) x ON true LEFT JOIN LATERAL (%s) y ON true ORDER BY c.a, c.b',
                $cand,
                $after,
                $this->x->options->batch,
                $this->side('c.a', 'x'),
                $this->side('c.b', 'y'),
            ), $params);
            if ($rows === []) {
                break;
            }
            $out = ['a' => [], 'b' => [], 'p' => [], 'v' => [], 'l' => []];
            $vetoes = ['a' => [], 'b' => [], 'p' => [], 'l' => []];
            $probeKey = null;
            $probe = null;
            foreach ($rows as $row) {
                $this->x->cursor['scored'] = Coerce::int($this->x->cursor['scored']) + 1;
                if ($row['x_k'] === null || $row['y_k'] === null) {
                    continue; // a row deleted since the key phase
                }
                $ka = Coerce::str($row['ka']);
                if ($ka !== $probeKey) {
                    $probeKey = $ka;
                    [$values] = $this->x->record($row, 'x_');
                    try {
                        $probe = Probe::of($this->x->profile, $fields, $this->x->pack, array_filter($values, static fn(?string $v): bool => $v !== null));
                    } catch (InvalidQuery) {
                        $probe = null; // a stored value longer than a probe may be: match() could not probe with this row either
                    }
                }
                if ($probe === null) {
                    $this->x->cursor['unprobed'] = Coerce::int($this->x->cursor['unprobed']) + 1;
                    continue;
                }
                [$values, $alt] = $this->x->record($row, 'y_');
                $comparisons = [];
                foreach ($probe->values as $field => $value) {
                    $comparisons[$field] = $this->x->comparators[$field]->compare($value, $values[$field] ?? null, $alt[$field] ?? null);
                }
                $pair = $policy->pair(null, $comparisons);
                $p = $pair->score->probability;
                [$levels, $present] = $pair->levels($codec, $fields);
                $verdict = VerdictCode::of($pair->verdict($thresholds))->value;
                if ($verdict !== 'v' && $present < self::MIN_PRESENT) {
                    $this->x->cursor['thin'] = Coerce::int($this->x->cursor['thin']) + 1;
                    continue;
                }
                if ($verdict === 'v') {
                    if ($p < $this->x->dedupe->veto) {
                        $vetoes['a'][] = $ka;
                        $vetoes['b'][] = Coerce::str($row['kb']);
                        $vetoes['p'][] = $p;
                        $vetoes['l'][] = LevelCodec::literal($levels);
                    }
                    continue;
                }
                $out['a'][] = $ka;
                $out['b'][] = Coerce::str($row['kb']);
                $out['p'][] = $p;
                $out['v'][] = $verdict;
                $out['l'][] = LevelCodec::literal($levels);
            }
            $last = $rows[count($rows) - 1];
            $this->x->cursor['at'] = [Coerce::str($last['ka']), Coerce::str($last['kb'])];
            $this->x->cursor['stored'] = Coerce::int($this->x->cursor['stored']) + count($out['a']);
            $this->x->cursor['vetoed'] = Coerce::int($this->x->cursor['vetoed'] ?? 0) + count($vetoes['a']);
            $this->x->connection->transactional(function (Connection $c) use ($pairs, $out, $veto, $vetoes): void {
                if ($vetoes['a'] !== []) {
                    $c->execute(
                        sprintf('INSERT INTO %1$s (tenant, a, b, probability, levels) SELECT :t, CAST(x.a AS %2$s), CAST(x.b AS %2$s), x.p, CAST(x.l AS smallint[]) FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:l AS text[])) AS x(a, b, p, l)', $veto, $this->x->type),
                        ['t' => $this->x->tenantKey, 'a' => PgArray::of($vetoes['a']), 'b' => PgArray::of($vetoes['b']), 'p' => PgArray::of($vetoes['p']), 'l' => PgArray::of($vetoes['l'])],
                    );
                }
                if ($out['a'] !== []) {
                    $c->execute(
                        sprintf('INSERT INTO %1$s (tenant, a, b, run_id, probability, verdict, levels, weights_version, origin) SELECT :t, CAST(x.a AS %2$s), CAST(x.b AS %2$s), :r, x.p, x.v, CAST(x.l AS smallint[]), :w, \'b\' FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:v AS text[]), CAST(:l AS text[])) AS x(a, b, p, v, l)', $pairs, $this->x->type),
                        ['t' => $this->x->tenantKey, 'r' => $this->x->run, 'w' => $this->x->model?->version, 'a' => PgArray::of($out['a']), 'b' => PgArray::of($out['b']), 'p' => PgArray::of($out['p']), 'v' => PgArray::of($out['v']), 'l' => PgArray::of($out['l'])],
                    );
                }
                $this->x->saveCursor($c);
            });
            $this->x->tick('score', Coerce::int($this->x->cursor['scored']));
        }
        foreach (['scored', 'stored', 'vetoed', 'unprobed', 'thin'] as $counter) {
            $this->x->stats['pairs_' . $counter] = Coerce::int($this->x->cursor[$counter] ?? 0);
        }
        $this->x->cursor = ['phase' => 'cluster', 'rows' => $this->x->cursor['rows'], 'keys' => $this->x->cursor['keys'], 'cand' => $this->x->cursor['cand'], 'vetoed' => Coerce::int($this->x->cursor['vetoed'] ?? 0), 'rules' => $this->x->cursor['rules'] ?? null];
    }

    /** One side's compared columns for the scoring stream, renamed with a prefix (two sides in one row). */
    private function side(string $id, string $prefix): string
    {
        $renamed = ['q.k AS ' . $prefix . '_k'];
        foreach ([...array_values($this->x->columns), ...array_values($this->x->alt)] as $column) {
            $renamed[] = sprintf('q.%s AS %s_%s', $column, $prefix, $column);
        }

        return sprintf('SELECT %s FROM (SELECT %s FROM %s s WHERE s.id = %s AND %s) q', implode(', ', $renamed), $this->x->select, $this->x->names->sidecar($this->x->index), $id, $this->x->tenantWhere('s.', $prefix));
    }

    // ------------------------------------------------------------------------------------------------------------------- C cluster

    private function cluster(): void
    {
        $pairsTable = $this->x->t('pairs');
        $decisionsTable = $this->x->t('decisions');
        $nodes = array_map(
            static fn(array $r): string => Coerce::str($r['k']),
            $this->x->connection->fetchAll(
                sprintf('SELECT CAST(id AS text) AS k FROM (SELECT a AS id FROM %1$s WHERE tenant = :t1 AND run_id = :r1 UNION SELECT b FROM %1$s WHERE tenant = :t2 AND run_id = :r2 UNION SELECT a FROM %2$s WHERE tenant = :t3 UNION SELECT b FROM %2$s WHERE tenant = :t4) n ORDER BY id', $pairsTable, $decisionsTable),
                ['t1' => $this->x->tenantKey, 't2' => $this->x->tenantKey, 't3' => $this->x->tenantKey, 't4' => $this->x->tenantKey, 'r1' => $this->x->run, 'r2' => $this->x->run],
            ),
        );
        $rank = array_flip($nodes);
        /** @var array<string, array{string, string, float, string, string}> $pairs a\x1fb => a, b, P, verdict, levels */
        $pairs = [];
        foreach ($this->x->connection->fetchAll(sprintf('SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v, CAST(levels AS text) AS l FROM %s WHERE tenant = :t AND run_id = :r ORDER BY a, b', $pairsTable), ['t' => $this->x->tenantKey, 'r' => $this->x->run]) as $row) {
            $a = Coerce::str($row['a']);
            $b = Coerce::str($row['b']);
            $pairs[$a . "\x1f" . $b] = [$a, $b, Coerce::float($row['p']), Coerce::str($row['v']), Coerce::str($row['l'])];
        }
        [$applied, $suspended, $decisionStats] = $this->decisions();

        // plain components over the match edges and the applied "same" decisions
        $parent = range(0, max(0, count($nodes) - 1));
        $find = static function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }

            return $x;
        };
        $union = static function (int $x, int $y) use (&$parent, $find): void {
            [$x, $y] = [$find($x), $find($y)];
            if ($x !== $y) {
                $parent[max($x, $y)] = min($x, $y);
            }
        };
        foreach ($pairs as [$a, $b, , $v]) {
            if (!isset($rank[$a], $rank[$b])) {
                continue; // an endpoint left the run's rows meanwhile (erased between the key phase and now)
            }
            if ($v === 'm' && !isset($applied[$a . "\x1f" . $b])) {
                $union($rank[$a], $rank[$b]);
            }
        }
        foreach ($applied as [$a, $b, $d]) {
            if (!isset($rank[$a], $rank[$b])) {
                continue; // an endpoint left the run's rows meanwhile (erased between the key phase and now)
            }
            if ($d === 's') {
                $union($rank[$a], $rank[$b]);
            }
        }
        $groups = [];
        foreach ($nodes as $r => $key) {
            $groups[$find($r)][] = $key;
        }
        $edges = $vetoes = $decided = $kept = [];
        foreach ($pairs as [$a, $b, $p, $v]) {
            if (!isset($rank[$a], $rank[$b])) {
                continue; // an endpoint left the run's rows meanwhile (erased between the key phase and now)
            }
            $root = $find($rank[$a]);
            if ($root !== $find($rank[$b])) {
                continue;
            }
            if ($v === 'm') {
                $edges[$root][] = [$a, $b, $p];
            }
        }
        // the vetoes are most of the scored pairs (6.6 of 6.9 million at 500k rows): streamed by key, only those inside a component kept;
        // the keyset pages walk a btree (without it every page sorted the whole table: quadratic)
        $this->x->connection->execute(sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (a, b)', $this->x->names->linkageDedupeName($this->x->profile->name, 'veto_' . $this->x->run . '_ab'), $this->x->t('veto_' . $this->x->run)));
        $at = null;
        $vetoCount = 0;
        while (true) {
            $params = [];
            $after = '';
            if ($at !== null) {
                $after = sprintf(' WHERE (v.a, v.b) > (CAST(:la AS %1$s), CAST(:lb AS %1$s))', $this->x->type);
                $params = ['la' => $at[0], 'lb' => $at[1]];
            }
            $batch = $this->x->connection->fetchAll(sprintf('SELECT CAST(v.a AS text) AS a, CAST(v.b AS text) AS b, v.probability AS p, CAST(v.levels AS text) AS l FROM %s v%s ORDER BY v.a, v.b LIMIT %d', $this->x->t('veto_' . $this->x->run), $after, max(10000, $this->x->options->batch)), $params);
            if ($batch === []) {
                break;
            }
            foreach ($batch as $row) {
                $a = Coerce::str($row['a']);
                $b = Coerce::str($row['b']);
                ++$vetoCount;
                // a row without an edge or a decision is in no component: its vetoes guard nothing
                if (isset($rank[$a], $rank[$b]) && ($root = $find($rank[$a])) === $find($rank[$b])) {
                    $p = Coerce::float($row['p']);
                    $vetoes[$root][] = [$a, $b, $p];
                    $kept[] = [$a, $b, $p, 'v', Coerce::str($row['l'])];
                }
            }
            $last = $batch[count($batch) - 1];
            $at = [Coerce::str($last['a']), Coerce::str($last['b'])];
        }
        foreach ($applied as [$a, $b, $d]) {
            if (!isset($rank[$a], $rank[$b])) {
                continue; // an endpoint left the run's rows meanwhile (erased between the key phase and now)
            }
            $root = $find($rank[$a]);
            if ($root === $find($rank[$b])) {
                $decided[$root][] = [$a, $b, $d];
            }
        }

        $members = [];
        $review = [];
        $local = 0;
        $rejected = 0;
        $conflicts = 0;
        $histogram = [];
        $largest = 0;
        foreach ($groups as $root => $group) {
            if (count($group) < 2) {
                continue;
            }
            $result = ConstrainedMerge::run($group, $edges[$root] ?? [], $vetoes[$root] ?? [], $decided[$root] ?? [], $this->x->dedupe->maxClusterSize);
            $cut = [];
            foreach ($result->rejected as [$a, $b]) {
                $cut[$a] = true;
                $cut[$b] = true;
                $review[$a . "\x1f" . $b] = [$a, $b, true];
                ++$rejected;
            }
            $conflicts += count($result->conflicts);
            foreach ($result->clusters as $cluster) {
                ++$local;
                $size = count($cluster);
                $histogram[$size] = ($histogram[$size] ?? 0) + 1;
                $largest = max($largest, $size);
                foreach ($cluster as $key) {
                    $members[] = [$key, $local, isset($cut[$key])];
                }
            }
        }
        foreach ($pairs as $id => [$a, $b, , $v]) {
            if ($v === 'r' && !isset($applied[$id])) {
                $review[$id] ??= [$a, $b, false];
            }
        }
        foreach ($suspended as $id => [$a, $b]) {
            $review[$id] ??= [$a, $b, false];
        }
        ksort($histogram);

        $this->x->connection->transactional(function (Connection $c) use ($members, $review, $pairs, $suspended, $kept): void {
            // the vetoes inside a component (the guard's evidence) join the stored pairs; the others go with the run-time table
            $c->execute(sprintf("DELETE FROM %s WHERE tenant = :t AND run_id = :r AND verdict = 'v'", $this->x->t('pairs')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            foreach (array_chunk($kept, 20000) as $chunk) {
                $c->execute(
                    sprintf("INSERT INTO %1\$s (tenant, a, b, run_id, probability, verdict, levels, weights_version, origin) SELECT :t, CAST(x.a AS %2\$s), CAST(x.b AS %2\$s), :r, x.p, 'v', CAST(x.l AS smallint[]), :w, 'b' FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:l AS text[])) AS x(a, b, p, l)", $this->x->t('pairs'), $this->x->type),
                    ['t' => $this->x->tenantKey, 'r' => $this->x->run, 'w' => $this->x->model?->version, 'a' => PgArray::of(array_column($chunk, 0)), 'b' => PgArray::of(array_column($chunk, 1)), 'p' => PgArray::of(array_column($chunk, 2)), 'l' => PgArray::of(array_column($chunk, 4))],
                );
            }
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('clusters_next')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('review_next')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            foreach (array_chunk($members, 20000) as $chunk) {
                $c->execute(
                    sprintf('INSERT INTO %s (tenant, run_id, id, local, guard_cut) SELECT :t, :r, CAST(x.i AS %s), x.l, x.g FROM unnest(CAST(:i AS text[]), CAST(:l AS int[]), CAST(:g AS boolean[])) AS x(i, l, g)', $this->x->t('clusters_next'), $this->x->type),
                    ['t' => $this->x->tenantKey, 'r' => $this->x->run, 'i' => PgArray::of(array_column($chunk, 0)), 'l' => PgArray::of(array_column($chunk, 1)), 'g' => PgArray::of(array_column($chunk, 2))],
                );
            }
            foreach (array_chunk($review, 20000, true) as $chunk) {
                $a = $b = $p = $l = $g = $prev = [];
                foreach ($chunk as $id => [$x, $y, $cut]) {
                    $a[] = $x;
                    $b[] = $y;
                    $p[] = $pairs[$id][2] ?? null;
                    $l[] = $pairs[$id][4] ?? null;
                    $g[] = $cut;
                    $prev[] = $suspended[$id][2] ?? null;
                }
                $c->execute(
                    sprintf('INSERT INTO %1$s (tenant, run_id, a, b, probability, levels, weights_version, guard_cut, previous) SELECT :t, :r, CAST(x.a AS %2$s), CAST(x.b AS %2$s), x.p, CAST(x.l AS smallint[]), CASE WHEN x.p IS NULL THEN NULL ELSE CAST(:w AS int) END, x.g, x.v FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:l AS text[]), CAST(:g AS boolean[]), CAST(:v AS text[])) AS x(a, b, p, l, g, v)', $this->x->t('review_next'), $this->x->type),
                    ['t' => $this->x->tenantKey, 'r' => $this->x->run, 'w' => $this->x->model?->version, 'a' => PgArray::of($a), 'b' => PgArray::of($b), 'p' => PgArray::of($p), 'l' => PgArray::of($l), 'g' => PgArray::of($g), 'v' => PgArray::of($prev)],
                );
            }
        });
        $this->x->stats['edges'] = count(array_filter($pairs, static fn(array $p): bool => $p[3] === 'm'));
        $this->x->stats['vetoes'] = $vetoCount;
        $this->x->stats['vetoes_kept'] = count($kept);
        $this->x->stats['clusters'] = $local;
        $this->x->stats['clustered_rows'] = count($members);
        $this->x->stats['largest_cluster'] = $largest;
        $this->x->stats['histogram'] = array_map(intval(...), array_combine(array_map(strval(...), array_keys($histogram)), $histogram));
        $this->x->stats['guard_cuts'] = $rejected;
        $this->x->stats['review'] = count($review);
        $this->x->stats['decision_conflicts'] = $conflicts;
        $this->x->stats = array_merge($this->x->stats, $decisionStats);
        $this->x->cursor['phase'] = 'swap';
    }

    /**
     * The tenant's decisions between rows that still exist and are on no erasure block list (an erased key never comes back through a
     * decision, whenever it was erased or imported): applied ones and, under on_change: suspend, the ones whose row changed since
     * the decision (their fingerprint differs), which return to the review queue with the previous decision.
     *
     * @return array{array<string, array{string, string, 's'|'d'}>, array<string, array{string, string, 's'|'d'}>, array<string, int>}
     */
    private function decisions(): array
    {
        $rows = $this->x->connection->fetchAll(sprintf(
            'SELECT CAST(d.a AS text) AS a, CAST(d.b AS text) AS b, d.decision, fa.fp IS NULL OR fb.fp IS NULL AS orphan, (d.fp_a IS NOT DISTINCT FROM fa.fp AND d.fp_b IS NOT DISTINCT FROM fb.fp) AS unchanged FROM %s d LEFT JOIN LATERAL (%s) fa ON true LEFT JOIN LATERAL (%s) fb ON true WHERE d.tenant = :t AND NOT EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest IN (%s, %s)) ORDER BY d.a, d.b',
            $this->x->t('decisions'),
            $this->x->fingerprintOf('d.a', 'fa'),
            $this->x->fingerprintOf('d.b', 'fb'),
            $this->x->t('erased'),
            Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:ea AS text)', 'CAST(d.a AS text)'),
            Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:eb AS text)', 'CAST(d.b AS text)'),
        ), ['t' => $this->x->tenantKey, 'e' => $this->x->tenantKey, 'ea' => $this->x->tenantKey, 'eb' => $this->x->tenantKey] + $this->x->erasureParams + $this->x->fingerprintParams('fa') + $this->x->fingerprintParams('fb'));
        $applied = $suspended = [];
        $stats = ['decisions' => 0, 'decisions_orphan' => 0, 'decisions_changed' => 0, 'decisions_suspended' => 0];
        foreach ($rows as $row) {
            $a = Coerce::str($row['a']);
            $b = Coerce::str($row['b']);
            $d = $row['decision'] === 's' ? 's' : 'd';
            ++$stats['decisions'];
            if ($row['orphan'] === true) {
                ++$stats['decisions_orphan'];
                continue;
            }
            if ($row['unchanged'] !== true) {
                ++$stats['decisions_changed'];
                if ($this->x->dedupe->onChange === Dedupe::SUSPEND) {
                    ++$stats['decisions_suspended'];
                    $suspended[$a . "\x1f" . $b] = [$a, $b, $d];
                    continue;
                }
            }
            $applied[$a . "\x1f" . $b] = [$a, $b, $d];
        }

        return [$applied, $suspended, $stats];
    }

    // ---------------------------------------------------------------------------------------------------------------------- R swap

    private function swap(): void
    {
        if ($this->x->options->dryRun) {
            $this->x->connection->transactional(function (Connection $c): void {
                $this->x->clearRun($c, $this->x->run);
                $c->execute(sprintf("UPDATE %s SET status = 'dry_run', finished_at = now(), cursor = '{}', stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r", $this->x->t('runs')), ['s' => RunContext::encode($this->x->stats), 't' => $this->x->tenantKey, 'r' => $this->x->run]);
            });
            $this->x->dropRuntime($this->x->run);
            $this->x->cursor = ['phase' => 'done'];

            return;
        }
        $next = $this->x->t('clusters_next');
        $live = $this->x->t('clusters');
        $this->x->connection->transactional(function (Connection $c) use ($next, $live): void {
            $c->fetchValue('SELECT pg_advisory_xact_lock(hashtext(:k))', ['k' => DedupeRun::mutationLock($this->x->profile->name, $this->x->tenantKey)]);
            $c->execute('SET LOCAL statement_timeout = 0');
            // keys on the block list are never taken in, whenever they were listed (an erasure committed after the key phase read the list,
            // a long transaction, an import): ONE anti-join of the run's output against the current list, no time gate (GDPR review H1)
            $erased = fn(string $column): string => sprintf('EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s)', $this->x->t('erased'), Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:f AS text)', 'CAST(' . $column . ' AS text)'));
            $ek = ['e' => $this->x->tenantKey, 'f' => $this->x->tenantKey] + $this->x->erasureParams;
            $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND (%s OR %s)', $this->x->t('review_next'), $erased('n.a'), $erased('n.b')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND (%s OR %s)', $this->x->t('pairs'), $erased('n.a'), $erased('n.b')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            $gone = $c->fetchAll(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND %s RETURNING n.local', $next, $erased('n.id')), ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $ek);
            if ($gone !== []) {
                // the clusters that held an erased key are merged again without it (a link through the erased person must not survive: H2)
                $this->recluster($c, array_values(array_unique(array_map(static fn(array $r): int => Coerce::int($r['local']), $gone))));
            }

            $this->carryOverIds($c);
            // a pair decided after this run read the decisions is not open any more (a suspended pair stays, unless decided again since)
            $c->execute(
                sprintf('DELETE FROM %1$s n USING %2$s d WHERE n.tenant = :t AND n.run_id = :r AND d.tenant = n.tenant AND d.a = n.a AND d.b = n.b AND (n.previous IS NULL OR d.decided_at >= (SELECT started_at FROM %3$s WHERE tenant = :u AND run_id = :s))', $this->x->t('review_next'), $this->x->t('decisions'), $this->x->t('runs')),
                ['t' => $this->x->tenantKey, 'r' => $this->x->run, 'u' => $this->x->tenantKey, 's' => $this->x->run],
            );
            $this->auditSuspended($c);
            $this->refreshStats($c, $next);

            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t', $live), ['t' => $this->x->tenantKey]);
            $c->execute(
                sprintf('INSERT INTO %s (tenant, id, cluster_id, run_id, guard_cut, fp, fp_version) SELECT n.tenant, n.id, n.cluster_id, n.run_id, n.guard_cut, f.fp, %d FROM %s n LEFT JOIN LATERAL (%s) f ON true WHERE n.tenant = :t AND n.run_id = :r', $live, Fingerprint::VERSION, $next, $this->x->fingerprintOf('n.id', 'f')),
                ['t' => $this->x->tenantKey, 'r' => $this->x->run] + $this->x->fingerprintParams('f'),
            );
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t', $this->x->t('review')), ['t' => $this->x->tenantKey]);
            $c->execute(
                sprintf('INSERT INTO %s (tenant, a, b, run_id, probability, levels, weights_version, guard_cut, previous) SELECT tenant, a, b, run_id, probability, levels, weights_version, guard_cut, previous FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('review'), $this->x->t('review_next')),
                ['t' => $this->x->tenantKey, 'r' => $this->x->run],
            );
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $next), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('review_next')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
            $c->execute(sprintf("UPDATE %s SET status = 'done', finished_at = now(), cursor = '{}', stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r", $this->x->t('runs')), ['s' => RunContext::encode($this->x->stats), 't' => $this->x->tenantKey, 'r' => $this->x->run]);
        });
        // after the commit: the runtime tables, the pairs of older runs and old run rows go (readers never needed them)
        $this->x->dropRuntime($this->x->run);
        $this->x->connection->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id <> :r', $this->x->t('pairs')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
        $this->x->connection->execute(
            sprintf("DELETE FROM %1\$s WHERE tenant = :t AND status NOT IN ('running', 'failed') AND run_id NOT IN (SELECT run_id FROM %1\$s WHERE tenant = :u ORDER BY run_id DESC LIMIT %2\$d)", $this->x->t('runs'), DedupeRun::KEEP_RUNS),
            ['t' => $this->x->tenantKey, 'u' => $this->x->tenantKey],
        );
        $this->x->cursor = ['phase' => 'done'];
    }

    /**
     * Each new cluster takes the id of the old cluster it shares the most members with (ties: the older id, then the new cluster's order),
     * each old id at most once; the others get a new id from the sequence. An old id not taken is `merged` into the new cluster holding most
     * of its members, else `gone`. Writes __cluster_ids and the stats ids_kept, ids_new, ids_retired.
     */
    private function carryOverIds(Connection $c): void
    {
        $next = $this->x->t('clusters_next');
        $overlap = $c->fetchAll(
            sprintf('SELECT n.local, o.cluster_id, count(*) AS n FROM %s n JOIN %s o ON o.tenant = n.tenant AND o.id = n.id WHERE n.tenant = :t AND n.run_id = :r GROUP BY n.local, o.cluster_id', $next, $this->x->t('clusters')),
            ['t' => $this->x->tenantKey, 'r' => $this->x->run],
        );
        $candidates = array_map(static fn(array $r): array => [Coerce::int($r['n']), Coerce::int($r['cluster_id']), Coerce::int($r['local'])], $overlap);
        usort($candidates, static fn(array $x, array $y): int => [$y[0], $x[1], $x[2]] <=> [$x[0], $y[1], $y[2]]);
        $assigned = [];
        $taken = [];
        foreach ($candidates as [, $old, $local]) {
            if (!isset($assigned[$local]) && !isset($taken[$old])) {
                $assigned[$local] = $old;
                $taken[$old] = $local;
            }
        }
        $locals = array_map(static fn(array $r): int => Coerce::int($r['local']), $c->fetchAll(sprintf('SELECT DISTINCT local FROM %s WHERE tenant = :t AND run_id = :r ORDER BY local', $next), ['t' => $this->x->tenantKey, 'r' => $this->x->run]));
        $fresh = array_values(array_filter($locals, static fn(int $l): bool => !isset($assigned[$l])));
        $ids = $fresh === [] ? [] : array_map(static fn(array $r): int => Coerce::int($r['id']), $c->fetchAll(sprintf('SELECT nextval(%s) AS id FROM generate_series(1, %d) ORDER BY 1', 'CAST(' . RunContext::quote($this->x->t('cluster_seq')) . ' AS regclass)', count($fresh))));
        $new = [];
        foreach ($fresh as $i => $local) {
            $assigned[$local] = $ids[$i];
            $new[] = $ids[$i];
        }
        foreach (array_chunk($assigned, 20000, true) as $chunk) {
            $c->execute(
                sprintf('UPDATE %s n SET cluster_id = m.id FROM unnest(CAST(:l AS int[]), CAST(:i AS bigint[])) AS m(l, id) WHERE n.tenant = :t AND n.run_id = :r AND n.local = m.l', $next),
                ['l' => PgArray::of(array_keys($chunk)), 'i' => PgArray::of(array_values($chunk)), 't' => $this->x->tenantKey, 'r' => $this->x->run],
            );
        }
        // the old ids that were not carried over: merged into the cluster holding most of their members, else gone
        $successor = [];
        foreach ($candidates as [, $old, $local]) {
            if (!isset($taken[$old]) && !isset($successor[$old])) {
                $successor[$old] = $assigned[$local];
            }
        }
        $old = array_map(static fn(array $r): int => Coerce::int($r['cluster_id']), $c->fetchAll(sprintf('SELECT DISTINCT cluster_id FROM %s WHERE tenant = :t', $this->x->t('clusters')), ['t' => $this->x->tenantKey]));
        $retired = array_values(array_filter($old, static fn(int $id): bool => !isset($taken[$id])));
        $ids = $this->x->t('cluster_ids');
        if ($new !== []) {
            $c->execute(sprintf("INSERT INTO %s (tenant, cluster_id, status) SELECT :t, x, 'active' FROM unnest(CAST(:i AS bigint[])) AS x ON CONFLICT (tenant, cluster_id) DO NOTHING", $ids), ['t' => $this->x->tenantKey, 'i' => PgArray::of($new)]);
        }
        if ($retired !== []) {
            $c->execute(
                sprintf("UPDATE %s c SET status = CASE WHEN m.s IS NULL THEN 'gone' ELSE 'merged' END, successor = m.s, changed_at = now() FROM unnest(CAST(:i AS bigint[]), CAST(:s AS bigint[])) AS m(i, s) WHERE c.tenant = :t AND c.cluster_id = m.i", $ids),
                ['i' => PgArray::of($retired), 's' => PgArray::of(array_map(static fn(int $id): ?int => $successor[$id] ?? null, $retired)), 't' => $this->x->tenantKey],
            );
        }
        // a kept id whose members changed (rows joined or left): the id is stable, its content is not
        $size = static function (array $rows): array {
            $out = [];
            foreach ($rows as $r) {
                \assert(is_array($r));
                $out[Coerce::int($r['k'])] = Coerce::int($r['n']);
            }

            return $out;
        };
        $oldSize = $size($c->fetchAll(sprintf('SELECT cluster_id AS k, count(*) AS n FROM %s WHERE tenant = :t GROUP BY cluster_id', $this->x->t('clusters')), ['t' => $this->x->tenantKey]));
        $newSize = $size($c->fetchAll(sprintf('SELECT local AS k, count(*) AS n FROM %s WHERE tenant = :t AND run_id = :r GROUP BY local', $next), ['t' => $this->x->tenantKey, 'r' => $this->x->run]));
        $shared = [];
        foreach ($overlap as $r) {
            $shared[Coerce::int($r['cluster_id']) . ':' . Coerce::int($r['local'])] = Coerce::int($r['n']);
        }
        $changed = 0;
        foreach ($taken as $old => $local) {
            $n = $shared[$old . ':' . $local] ?? 0;
            $changed += ($oldSize[$old] ?? 0) !== $n || ($newSize[$local] ?? 0) !== $n ? 1 : 0;
        }
        $this->x->stats['ids_kept'] = count($taken);
        $this->x->stats['ids_changed'] = $changed;
        $this->x->stats['ids_new'] = count($new);
        $this->x->stats['ids_retired'] = count($retired);
    }

    /**
     * The run's numbers again from what the swap puts live: the erasure filter and the re-clustering at the swap (and a pair decided since)
     * changed clusters, edges and the open queue after the cluster phase counted them (GDPR review LOW).
     */
    private function refreshStats(Connection $c, string $next): void
    {
        $t = ['t' => $this->x->tenantKey, 'r' => $this->x->run];
        $histogram = [];
        $rows = 0;
        foreach ($c->fetchAll(sprintf('SELECT size, count(*) AS n FROM (SELECT count(*) AS size FROM %s WHERE tenant = :t AND run_id = :r GROUP BY local) q GROUP BY size ORDER BY size', $next), $t) as $row) {
            $size = Coerce::int($row['size']);
            $histogram[(string) $size] = Coerce::int($row['n']);
            $rows += $size * Coerce::int($row['n']);
        }
        $this->x->stats['clusters'] = array_sum($histogram);
        $this->x->stats['clustered_rows'] = $rows;
        $this->x->stats['largest_cluster'] = $histogram === [] ? 0 : max(array_map(intval(...), array_keys($histogram)));
        $this->x->stats['histogram'] = $histogram;
        $this->x->stats['edges'] = Coerce::int($c->fetchValue(sprintf("SELECT count(*) FROM %s WHERE tenant = :t AND run_id = :r AND verdict = 'm'", $this->x->t('pairs')), $t));
        $this->x->stats['review'] = Coerce::int($c->fetchValue(sprintf('SELECT count(*) FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('review_next')), $t));
    }

    /**
     * The given clusters of the run's output once more through ConstrainedMerge, over their members left after the erasure filter, the
     * run's stored edges and vetoes between them and the decisions that apply: the largest part keeps the local number, the other parts
     * get new ones, a row left alone leaves (as Erasure::recluster() does for a forget outside a run).
     *
     * @param list<int> $locals
     */
    private function recluster(Connection $c, array $locals): void
    {
        $next = $this->x->t('clusters_next');
        $t = ['t' => $this->x->tenantKey, 'r' => $this->x->run];
        $fresh = Coerce::int($c->fetchValue(sprintf('SELECT coalesce(max(local), 0) + 1 FROM %s WHERE tenant = :t AND run_id = :r', $next), $t));
        [$applied] = $this->decisions();
        foreach ($locals as $local) {
            $members = array_map(static fn(array $r): string => Coerce::str($r['k']), $c->fetchAll(sprintf('SELECT CAST(id AS text) AS k FROM %s WHERE tenant = :t AND run_id = :r AND local = :l ORDER BY id', $next), $t + ['l' => $local]));
            $in = array_flip($members);
            $edges = $vetoes = [];
            foreach ($c->fetchAll(sprintf("SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v FROM %s WHERE tenant = :t AND run_id = :r AND verdict IN ('m', 'v') AND a = ANY(CAST(:ma AS %s[])) AND b = ANY(CAST(:mb AS %s[])) ORDER BY a, b", $this->x->t('pairs'), $this->x->type, $this->x->type), $t + ['ma' => PgArray::of($members), 'mb' => PgArray::of($members)]) as $row) {
                $pair = [Coerce::str($row['a']), Coerce::str($row['b']), Coerce::float($row['p'])];
                if ($row['v'] === 'm') {
                    $edges[] = $pair;
                } else {
                    $vetoes[] = $pair;
                }
            }
            $decided = array_values(array_filter($applied, static fn(array $d): bool => isset($in[$d[0]], $in[$d[1]])));
            $result = ConstrainedMerge::run($members, $edges, $vetoes, $decided, $this->x->dedupe->maxClusterSize);
            $parts = $result->clusters;
            usort($parts, static fn(array $x, array $y): int => count($y) <=> count($x));
            $placed = $parts === [] ? [] : array_merge(...$parts);
            $alone = array_values(array_diff($members, $placed));
            if ($alone !== []) {
                $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:g AS %s[]))', $next, $this->x->type), $t + ['g' => PgArray::of($alone)]);
            }
            foreach (array_slice($parts, 1) as $part) {
                $c->execute(sprintf('UPDATE %s SET local = :n WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:p AS %s[]))', $next, $this->x->type), $t + ['n' => $fresh++, 'p' => PgArray::of($part)]);
            }
            $cut = [];
            foreach ($result->rejected as [$a, $b]) {
                $cut[$a] = $cut[$b] = true;
            }
            if ($cut !== []) {
                $c->execute(sprintf('UPDATE %s SET guard_cut = true WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:p AS %s[]))', $next, $this->x->type), $t + ['p' => PgArray::of(array_map(strval(...), array_keys($cut)))]);
            }
        }
    }

    /**
     * One `suspend` audit row per decision this run sends back to review (on_change: suspend) that the live queue does not hold as
     * suspended yet: a decision suspended run after run is logged once. Actor `system:dedupe`, via `command`; inside the swap transaction.
     */
    private function auditSuspended(Connection $c): void
    {
        $rows = $c->fetchAll(
            sprintf(
                'SELECT CAST(n.a AS text) AS a, CAST(n.b AS text) AS b, n.previous, d.decision_id FROM %1$s n LEFT JOIN %2$s d ON d.tenant = n.tenant AND d.a = n.a AND d.b = n.b
                 WHERE n.tenant = :t AND n.run_id = :r AND n.previous IS NOT NULL AND NOT EXISTS (SELECT 1 FROM %3$s l WHERE l.tenant = n.tenant AND l.a = n.a AND l.b = n.b AND l.previous IS NOT NULL) ORDER BY n.a, n.b',
                $this->x->t('review_next'),
                $this->x->t('decisions'),
                $this->x->t('review'),
            ),
            ['t' => $this->x->tenantKey, 'r' => $this->x->run],
        );
        foreach ($rows as $row) {
            AuditChain::append($c, $this->x->t('decision_log'), $this->x->dedupe->auditChain, $this->x->tenantKey, 'suspend', Coerce::str($row['a']), Coerce::str($row['b']), $this->x->type, null, Coerce::str($row['previous']), $row['decision_id'] === null ? null : Coerce::int($row['decision_id']), 'system:dedupe', 'command', false);
        }
        $this->x->stats['decisions_suspended_new'] = count($rows);
    }
}
