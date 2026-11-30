<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Compare\Comparison;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Exception\DedupeRefused;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Review\AuditChain;
use Fuzzphony\RecordLinkage\Scoring\RuleSet;
use Fuzzphony\RecordLinkage\Scoring\Scorer;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) One dedupe run of one profile and tenant: the phases of DedupeRun, their cursor and their stats. Built per call
 * of DedupeRun::run() (which holds the run's advisory lock).
 */
final class DedupeTask
{
    /** The minimum of compared fields present on both sides for a pair to be an edge (a row of empty fields never links two entities). */
    public const int MIN_PRESENT = 2;

    private int $run = 0;
    /** @var array<string, mixed> */
    private array $cursor = [];
    /** @var array<string, mixed> */
    private array $stats = [];
    private readonly string $type;
    private readonly string $select;
    /** @var array<string, string> */
    private readonly array $columns;
    /** @var array<string, string> */
    private readonly array $alt;
    /** salt and pepper of the erasure digest */
    private readonly string $erasureSalt;
    /** @var array<string, string> the bound pepper of the erasure salt */
    private readonly array $erasureParams;
    private readonly RowFingerprints $fingerprints;
    private ?Weights $model = null;

    /**
     * @param array<string, Working>    $comparators
     * @param \Closure(): Weights       $weights
     * @param (\Closure(string, int): void)|null $progress
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Names $names,
        private readonly ProfileDefinition $profile,
        private readonly Dedupe $dedupe,
        private readonly IndexDefinition $index,
        private readonly bool|int|float|string|null $tenant,
        private readonly string $tenantKey,
        private readonly LocalePack $pack,
        private readonly array $comparators,
        private readonly \Closure $weights,
        private readonly DedupeOptions $options,
        private readonly ?\Closure $progress,
        Pepper $pepper = new Pepper(),
    ) {
        $this->type = Types::id($index->idType);
        [$this->select, $this->columns, $this->alt] = (new Blocking($index, $names, $profile, $pack))->select($profile->fields());
        $this->erasureSalt = $pepper->salt($names);
        $this->erasureParams = $pepper->params();
        $this->fingerprints = new RowFingerprints($names, $profile, $index, $pack, $tenant);
    }

    public function execute(): DedupeResult
    {
        // a crash after a swap committed, before its run-time tables were dropped, leaves them: the next run drops them
        foreach ($this->connection->fetchAll(sprintf("SELECT run_id FROM %s WHERE tenant = :t AND status NOT IN ('running', 'failed') ORDER BY run_id DESC LIMIT 3", $this->t('runs')), ['t' => $this->tenantKey]) as $done) {
            $this->dropRuntime(Coerce::int($done['run_id']));
        }
        $open = $this->connection->fetchAll(
            sprintf("SELECT run_id, status, weights_version, CAST(cursor AS text) AS cursor, CAST(stats AS text) AS stats FROM %s WHERE tenant = :t AND status IN ('running', 'failed') ORDER BY run_id DESC LIMIT 1", $this->t('runs')),
            ['t' => $this->tenantKey],
        )[0] ?? null;
        if ($open !== null && $this->options->restart) {
            $this->abort(Coerce::int($open['run_id']));
            $open = null;
        }
        if ($open !== null && !$this->options->resume) {
            throw new DedupeRefused(sprintf('Linkage profile "%s"%s has an unfinished dedupe run #%d (%s): run again with --resume to continue it or --restart to discard it.', $this->profile->name, $this->tenantKey === '' ? '' : ' (this tenant)', Coerce::int($open['run_id']), Coerce::str($open['status'])));
        }
        $this->model = ($this->weights)();
        if ($open !== null) {
            if (Coerce::int($open['weights_version']) !== $this->model->version) {
                throw new DedupeRefused(sprintf('The active weights of linkage profile "%s" changed since dedupe run #%d started: run again with --restart.', $this->profile->name, Coerce::int($open['run_id'])));
            }
            $this->cursor = self::decode(Coerce::str($open['cursor']));
            if (($this->cursor['rules'] ?? null) !== $this->rulesHash()) {
                throw new DedupeRefused(sprintf('The rules or thresholds of linkage profile "%s" changed since dedupe run #%d started: run again with --restart.', $this->profile->name, Coerce::int($open['run_id'])));
            }
            $this->run = Coerce::int($open['run_id']);
            $this->stats = self::decode(Coerce::str($open['stats']));
            $this->connection->execute(sprintf("UPDATE %s SET status = 'running' WHERE tenant = :t AND run_id = :r", $this->t('runs')), ['t' => $this->tenantKey, 'r' => $this->run]);
            $this->verify();
        } else {
            $this->cursor = ['phase' => 'keys', 'last' => null, 'rows' => 0, 'keys' => 0, 'rules' => $this->rulesHash()];
            $this->run = Coerce::int($this->connection->fetchValue(
                sprintf("INSERT INTO %s (tenant, kind, weights_version, watermark, cursor) VALUES (:t, 'batch', :w, now() - make_interval(secs => %d), CAST(:c AS jsonb)) RETURNING run_id", $this->t('runs'), DedupeRun::WATERMARK_OVERLAP),
                ['t' => $this->tenantKey, 'w' => $this->model->version, 'c' => self::encode($this->cursor)],
            ));
        }
        try {
            foreach (['keys', 'pairs', 'score', 'cluster', 'swap'] as $phase) {
                if ($this->cursor['phase'] !== $phase) {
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
                $seconds = is_array($this->stats['seconds'] ?? null) ? $this->stats['seconds'] : [];
                $seconds[$phase] = round(Coerce::float($seconds[$phase] ?? 0.0) + (hrtime(true) - $started) / 1e9, 3);
                $this->stats['seconds'] = $seconds;
                $this->save();
            }
        } catch (\Throwable $e) {
            // the cursor of the last committed batch stays: --resume continues from there; no message text (it could quote a value)
            $this->stats['error'] = $e::class;
            $this->connection->execute(sprintf("UPDATE %s SET status = 'failed', stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r", $this->t('runs')), ['s' => self::encode($this->stats), 't' => $this->tenantKey, 'r' => $this->run]);

            throw $e;
        }

        return new DedupeResult($this->profile->name, $this->tenantKey, $this->run, $this->options->dryRun ? 'dry_run' : 'done', $this->stats);
    }

    /** The scoring after the weights: the rules and the thresholds (a resumed run must not mix pairs scored under two rule sets). */
    private function rulesHash(): string
    {
        return hash('sha256', serialize([$this->profile->rules, $this->profile->thresholds]));
    }

    /** After a crash the UNLOGGED tables are empty: a phase whose input is gone (row count differs from the cursor) is redone. */
    private function verify(): void
    {
        $phase = $this->cursor['phase'];
        // (the key phase too: a crash in it empties the keys written so far, and continuing from the cursor would silently lose them)
        if (in_array($phase, ['keys', 'pairs', 'score', 'cluster', 'swap'], true) && $this->count($this->t('keys_' . $this->run)) !== Coerce::int($this->cursor['keys'] ?? 0)) {
            $this->cursor = ['phase' => 'keys', 'last' => null, 'rows' => 0, 'keys' => 0, 'rules' => $this->rulesHash()];
        } elseif ($phase === 'score' && $this->count($this->t('cand_' . $this->run)) !== Coerce::int($this->cursor['cand'] ?? 0)) {
            $this->cursor['phase'] = 'pairs';
        } elseif (in_array($phase, ['score', 'cluster', 'swap'], true) && $this->count($this->t('veto_' . $this->run)) !== Coerce::int($this->cursor['vetoed'] ?? 0)) {
            $this->cursor['phase'] = 'score'; // the vetoes are gone: score again from the first pair (the candidates are intact, checked above)
            $this->resetScoring();
        } elseif ($phase === 'swap') {
            $this->cursor['phase'] = 'cluster'; // its tables are UNLOGGED too; clustering is cheap and deterministic
        }
    }

    private function count(string $table): int
    {
        if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $table]) !== true) {
            return -1;
        }

        return Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s', $table)));
    }

    // ---------------------------------------------------------------------------------------------------------------------- K keys

    private function keys(): void
    {
        $keys = $this->t('keys_' . $this->run);
        $this->connection->execute(sprintf("CREATE UNLOGGED TABLE IF NOT EXISTS %s (tenant text NOT NULL DEFAULT '', kind smallint NOT NULL, key text NOT NULL, sub text NOT NULL, id %s NOT NULL)", $keys, $this->type));
        if ($this->cursor['last'] === null) {
            $this->connection->execute(sprintf('TRUNCATE %s', $keys));
            $this->cursor['rows'] = 0;
            $this->cursor['keys'] = 0;
        }
        $blockKeys = new BlockKeys($this->profile, $this->pack);
        while (true) {
            $params = ['e' => $this->tenantKey] + $this->erasureParams + $this->tenantParams('t');
            $after = '';
            if ($this->cursor['last'] !== null) {
                $after = sprintf(' AND s.id > CAST(:last AS %s)', $this->type);
                $params['last'] = Coerce::str($this->cursor['last']);
            }
            $rows = $this->connection->fetchAll(sprintf(
                'SELECT %s FROM %s s WHERE %s%s AND NOT EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s) ORDER BY s.id LIMIT %d',
                $this->select,
                $this->names->sidecar($this->index),
                $this->tenantWhere('s.', 't'),
                $after,
                $this->t('erased'),
                Fingerprint::digestSql($this->erasureSalt, 'CAST(:e AS text)', 'CAST(s.id AS text)'),
                $this->options->batch,
            ), $params);
            if ($rows === []) {
                break;
            }
            $kinds = $texts = $subs = $ids = [];
            foreach ($rows as $row) {
                [$values, $alt] = $this->record($row, '');
                foreach ($blockKeys->of($values, $alt) as [$kind, $key, $sub]) {
                    $kinds[] = $kind;
                    $texts[] = $key;
                    $subs[] = $sub;
                    $ids[] = Coerce::str($row['k']);
                }
            }
            $this->cursor['last'] = Coerce::str($rows[count($rows) - 1]['k']);
            $this->cursor['rows'] = Coerce::int($this->cursor['rows']) + count($rows);
            $this->cursor['keys'] = Coerce::int($this->cursor['keys']) + count($ids);
            $this->connection->transactional(function (Connection $c) use ($keys, $kinds, $texts, $subs, $ids): void {
                if ($ids !== []) {
                    $c->execute(
                        sprintf('INSERT INTO %s (tenant, kind, key, sub, id) SELECT :t, x.k, x.y, x.s, CAST(x.i AS %s) FROM unnest(CAST(:k AS smallint[]), CAST(:y AS text[]), CAST(:s AS text[]), CAST(:i AS text[])) AS x(k, y, s, i)', $keys, $this->type),
                        ['t' => $this->tenantKey, 'k' => self::literal($kinds), 'y' => self::literal($texts), 's' => self::literal($subs), 'i' => self::literal($ids)],
                    );
                }
                $this->saveCursor($c);
            });
            $this->tick('keys', Coerce::int($this->cursor['rows']));
        }
        $this->connection->execute(sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (kind, key, sub)', $this->names->linkageDedupeName($this->profile->name, 'keys_' . $this->run . '_k'), $keys));
        $this->connection->execute(sprintf('ANALYZE %s', $keys));
        $this->stats['rows'] = $this->cursor['rows'];
        $this->stats['keys'] = $this->cursor['keys'];
        $this->cursor = ['phase' => 'pairs', 'rows' => $this->cursor['rows'], 'keys' => $this->cursor['keys'], 'rules' => $this->cursor['rules'] ?? null];
    }

    // --------------------------------------------------------------------------------------------------------------------- P pairs

    private function pairs(): void
    {
        $keys = $this->t('keys_' . $this->run);
        $cand = $this->t('cand_' . $this->run);
        $cap = $this->dedupe->blockCap;
        $this->connection->execute(sprintf("CREATE UNLOGGED TABLE IF NOT EXISTS %s (tenant text NOT NULL DEFAULT '', a %2\$s NOT NULL, b %2\$s NOT NULL, PRIMARY KEY (tenant, a, b))", $cand, $this->type));
        $this->connection->transactional(function (Connection $c) use ($keys, $cand, $cap): void {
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
            ), ['t' => $this->tenantKey, 'u' => $this->tenantKey]);
        });
        $giant = $this->connection->fetchAll(sprintf(
            "SELECT count(DISTINCT (kind, key)) AS blocks, count(*) FILTER (WHERE n > %2\$d) AS skipped FROM (SELECT kind, key, sub, count(*) AS n FROM %1\$s k WHERE (kind, key) IN (SELECT kind, key FROM %1\$s GROUP BY kind, key HAVING count(*) > %2\$d) GROUP BY kind, key, sub) g",
            $keys,
            $cap,
        ))[0];
        $this->connection->execute(sprintf('ANALYZE %s', $cand));
        $this->cursor['cand'] = $this->count($cand);
        $this->stats['candidates'] = $this->cursor['cand'];
        $this->stats['giant_blocks'] = Coerce::int($giant['blocks']);
        $this->stats['giant_blocks_skipped'] = Coerce::int($giant['skipped']);
        $this->cursor['phase'] = 'score';
        $this->resetScoring();
    }

    private function resetScoring(): void
    {
        $this->cursor['at'] = null;
        foreach (['scored', 'stored', 'vetoed', 'unprobed', 'thin'] as $counter) {
            $this->cursor[$counter] = 0;
        }
    }

    // --------------------------------------------------------------------------------------------------------------------- S score

    private function score(): void
    {
        \assert($this->model !== null);
        $cand = $this->t('cand_' . $this->run);
        $pairs = $this->t('pairs');
        $scorer = new Scorer($this->model->model);
        $thresholds = $this->profile->thresholds;
        $rules = RuleSet::of($this->profile, $thresholds); // the same rules as a lookup: a cap / floor holds here too
        $levelIndex = array_map(static fn(Working $c): array => array_flip($c->levels()), $this->comparators);
        $fields = $this->profile->fields();
        $veto = $this->t('veto_' . $this->run);
        // the vetoes (P < veto) are most of the scored pairs and only the few inside a component matter: an UNLOGGED table until clustering
        $this->connection->execute(sprintf("CREATE UNLOGGED TABLE IF NOT EXISTS %s (tenant text NOT NULL DEFAULT '', a %2\$s NOT NULL, b %2\$s NOT NULL, probability real NOT NULL, levels smallint[] NOT NULL)", $veto, $this->type));
        if ($this->cursor['at'] === null) {
            // a scoring batch commits with its cursor, so no pair of this run lies beyond it; a run restarted at this phase starts clean
            $this->connection->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $pairs), ['t' => $this->tenantKey, 'r' => $this->run]);
            $this->connection->execute(sprintf('TRUNCATE %s', $veto));
        }
        while (true) {
            $params = ['t' => $this->tenantKey] + $this->tenantParams('x') + $this->tenantParams('y');
            $after = '';
            if (is_array($this->cursor['at'])) {
                $after = sprintf(' AND (a, b) > (CAST(:la AS %1$s), CAST(:lb AS %1$s))', $this->type);
                $params['la'] = Coerce::str($this->cursor['at'][0]);
                $params['lb'] = Coerce::str($this->cursor['at'][1]);
            }
            $rows = $this->connection->fetchAll(sprintf(
                'SELECT CAST(c.a AS text) AS ka, CAST(c.b AS text) AS kb, x.*, y.* FROM (SELECT a, b FROM %s WHERE tenant = :t%s ORDER BY a, b LIMIT %d) c LEFT JOIN LATERAL (%s) x ON true LEFT JOIN LATERAL (%s) y ON true ORDER BY c.a, c.b',
                $cand,
                $after,
                $this->options->batch,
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
                $this->cursor['scored'] = Coerce::int($this->cursor['scored']) + 1;
                if ($row['x_k'] === null || $row['y_k'] === null) {
                    continue; // a row deleted since the key phase
                }
                $ka = Coerce::str($row['ka']);
                if ($ka !== $probeKey) {
                    $probeKey = $ka;
                    [$values] = $this->record($row, 'x_');
                    try {
                        $probe = Probe::of($this->profile, $fields, $this->pack, array_filter($values, static fn(?string $v): bool => $v !== null));
                    } catch (InvalidQuery) {
                        $probe = null; // a stored value longer than a probe may be: match() could not probe with this row either
                    }
                }
                if ($probe === null) {
                    $this->cursor['unprobed'] = Coerce::int($this->cursor['unprobed']) + 1;
                    continue;
                }
                [$values, $alt] = $this->record($row, 'y_');
                $comparisons = [];
                foreach ($probe->values as $field => $value) {
                    $comparisons[$field] = $this->comparators[$field]->compare($value, $values[$field] ?? null, $alt[$field] ?? null);
                }
                $score = $rules->apply($scorer->score($comparisons), $comparisons);
                $p = $score->probability;
                $levels = [];
                $present = 0;
                $byField = [];
                foreach ($score->fields as $f) {
                    $byField[$f->name] = $f->level;
                }
                foreach ($fields as $field) {
                    $level = $byField[$field] ?? Comparison::MISSING;
                    $levels[] = $levelIndex[$field][$level];
                    $present += $level === Comparison::MISSING ? 0 : 1;
                }
                $verdict = match (true) {
                    $p >= $thresholds->match => 'm',
                    $p >= $thresholds->review => 'r',
                    default => 'v',
                };
                if ($verdict !== 'v' && $present < self::MIN_PRESENT) {
                    $this->cursor['thin'] = Coerce::int($this->cursor['thin']) + 1;
                    continue;
                }
                if ($verdict === 'v') {
                    if ($p < $this->dedupe->veto) {
                        $vetoes['a'][] = $ka;
                        $vetoes['b'][] = Coerce::str($row['kb']);
                        $vetoes['p'][] = $p;
                        $vetoes['l'][] = '{' . implode(',', $levels) . '}';
                    }
                    continue;
                }
                $out['a'][] = $ka;
                $out['b'][] = Coerce::str($row['kb']);
                $out['p'][] = $p;
                $out['v'][] = $verdict;
                $out['l'][] = '{' . implode(',', $levels) . '}';
            }
            $last = $rows[count($rows) - 1];
            $this->cursor['at'] = [Coerce::str($last['ka']), Coerce::str($last['kb'])];
            $this->cursor['stored'] = Coerce::int($this->cursor['stored']) + count($out['a']);
            $this->cursor['vetoed'] = Coerce::int($this->cursor['vetoed'] ?? 0) + count($vetoes['a']);
            $this->connection->transactional(function (Connection $c) use ($pairs, $out, $veto, $vetoes): void {
                if ($vetoes['a'] !== []) {
                    $c->execute(
                        sprintf('INSERT INTO %1$s (tenant, a, b, probability, levels) SELECT :t, CAST(x.a AS %2$s), CAST(x.b AS %2$s), x.p, CAST(x.l AS smallint[]) FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:l AS text[])) AS x(a, b, p, l)', $veto, $this->type),
                        ['t' => $this->tenantKey, 'a' => self::literal($vetoes['a']), 'b' => self::literal($vetoes['b']), 'p' => self::literal($vetoes['p']), 'l' => self::literal($vetoes['l'])],
                    );
                }
                if ($out['a'] !== []) {
                    $c->execute(
                        sprintf('INSERT INTO %1$s (tenant, a, b, run_id, probability, verdict, levels, weights_version, origin) SELECT :t, CAST(x.a AS %2$s), CAST(x.b AS %2$s), :r, x.p, x.v, CAST(x.l AS smallint[]), :w, \'b\' FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:v AS text[]), CAST(:l AS text[])) AS x(a, b, p, v, l)', $pairs, $this->type),
                        ['t' => $this->tenantKey, 'r' => $this->run, 'w' => $this->model?->version, 'a' => self::literal($out['a']), 'b' => self::literal($out['b']), 'p' => self::literal($out['p']), 'v' => self::literal($out['v']), 'l' => self::literal($out['l'])],
                    );
                }
                $this->saveCursor($c);
            });
            $this->tick('score', Coerce::int($this->cursor['scored']));
        }
        foreach (['scored', 'stored', 'vetoed', 'unprobed', 'thin'] as $counter) {
            $this->stats['pairs_' . $counter] = Coerce::int($this->cursor[$counter] ?? 0);
        }
        $this->cursor = ['phase' => 'cluster', 'rows' => $this->cursor['rows'], 'keys' => $this->cursor['keys'], 'cand' => $this->cursor['cand'], 'vetoed' => Coerce::int($this->cursor['vetoed'] ?? 0), 'rules' => $this->cursor['rules'] ?? null];
    }

    /** One side's compared columns for the scoring stream, renamed with a prefix (two sides in one row). */
    private function side(string $id, string $prefix): string
    {
        $renamed = ['q.k AS ' . $prefix . '_k'];
        foreach ([...array_values($this->columns), ...array_values($this->alt)] as $column) {
            $renamed[] = sprintf('q.%s AS %s_%s', $column, $prefix, $column);
        }

        return sprintf('SELECT %s FROM (SELECT %s FROM %s s WHERE s.id = %s AND %s) q', implode(', ', $renamed), $this->select, $this->names->sidecar($this->index), $id, $this->tenantWhere('s.', $prefix));
    }

    // ------------------------------------------------------------------------------------------------------------------- C cluster

    private function cluster(): void
    {
        $pairsTable = $this->t('pairs');
        $decisionsTable = $this->t('decisions');
        $nodes = array_map(
            static fn(array $r): string => Coerce::str($r['k']),
            $this->connection->fetchAll(
                sprintf('SELECT CAST(id AS text) AS k FROM (SELECT a AS id FROM %1$s WHERE tenant = :t1 AND run_id = :r1 UNION SELECT b FROM %1$s WHERE tenant = :t2 AND run_id = :r2 UNION SELECT a FROM %2$s WHERE tenant = :t3 UNION SELECT b FROM %2$s WHERE tenant = :t4) n ORDER BY id', $pairsTable, $decisionsTable),
                ['t1' => $this->tenantKey, 't2' => $this->tenantKey, 't3' => $this->tenantKey, 't4' => $this->tenantKey, 'r1' => $this->run, 'r2' => $this->run],
            ),
        );
        $rank = array_flip($nodes);
        /** @var array<string, array{string, string, float, string, string}> $pairs a\x1fb => a, b, P, verdict, levels */
        $pairs = [];
        foreach ($this->connection->fetchAll(sprintf('SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v, CAST(levels AS text) AS l FROM %s WHERE tenant = :t AND run_id = :r ORDER BY a, b', $pairsTable), ['t' => $this->tenantKey, 'r' => $this->run]) as $row) {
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
        $this->connection->execute(sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (a, b)', $this->names->linkageDedupeName($this->profile->name, 'veto_' . $this->run . '_ab'), $this->t('veto_' . $this->run)));
        $at = null;
        $vetoCount = 0;
        while (true) {
            $params = [];
            $after = '';
            if ($at !== null) {
                $after = sprintf(' WHERE (v.a, v.b) > (CAST(:la AS %1$s), CAST(:lb AS %1$s))', $this->type);
                $params = ['la' => $at[0], 'lb' => $at[1]];
            }
            $batch = $this->connection->fetchAll(sprintf('SELECT CAST(v.a AS text) AS a, CAST(v.b AS text) AS b, v.probability AS p, CAST(v.levels AS text) AS l FROM %s v%s ORDER BY v.a, v.b LIMIT %d', $this->t('veto_' . $this->run), $after, max(10000, $this->options->batch)), $params);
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
            $result = ConstrainedMerge::run($group, $edges[$root] ?? [], $vetoes[$root] ?? [], $decided[$root] ?? [], $this->dedupe->maxClusterSize);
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

        $this->connection->transactional(function (Connection $c) use ($members, $review, $pairs, $suspended, $kept): void {
            // the vetoes inside a component (the guard's evidence) join the stored pairs; the others go with the run-time table
            $c->execute(sprintf("DELETE FROM %s WHERE tenant = :t AND run_id = :r AND verdict = 'v'", $this->t('pairs')), ['t' => $this->tenantKey, 'r' => $this->run]);
            foreach (array_chunk($kept, 20000) as $chunk) {
                $c->execute(
                    sprintf("INSERT INTO %1\$s (tenant, a, b, run_id, probability, verdict, levels, weights_version, origin) SELECT :t, CAST(x.a AS %2\$s), CAST(x.b AS %2\$s), :r, x.p, 'v', CAST(x.l AS smallint[]), :w, 'b' FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:l AS text[])) AS x(a, b, p, l)", $this->t('pairs'), $this->type),
                    ['t' => $this->tenantKey, 'r' => $this->run, 'w' => $this->model?->version, 'a' => self::literal(array_column($chunk, 0)), 'b' => self::literal(array_column($chunk, 1)), 'p' => self::literal(array_column($chunk, 2)), 'l' => self::literal(array_column($chunk, 4))],
                );
            }
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->t('clusters_next')), ['t' => $this->tenantKey, 'r' => $this->run]);
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->t('review_next')), ['t' => $this->tenantKey, 'r' => $this->run]);
            foreach (array_chunk($members, 20000) as $chunk) {
                $c->execute(
                    sprintf('INSERT INTO %s (tenant, run_id, id, local, guard_cut) SELECT :t, :r, CAST(x.i AS %s), x.l, x.g FROM unnest(CAST(:i AS text[]), CAST(:l AS int[]), CAST(:g AS boolean[])) AS x(i, l, g)', $this->t('clusters_next'), $this->type),
                    ['t' => $this->tenantKey, 'r' => $this->run, 'i' => self::literal(array_column($chunk, 0)), 'l' => self::literal(array_column($chunk, 1)), 'g' => self::literal(array_column($chunk, 2))],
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
                    sprintf('INSERT INTO %1$s (tenant, run_id, a, b, probability, levels, weights_version, guard_cut, previous) SELECT :t, :r, CAST(x.a AS %2$s), CAST(x.b AS %2$s), x.p, CAST(x.l AS smallint[]), CASE WHEN x.p IS NULL THEN NULL ELSE CAST(:w AS int) END, x.g, x.v FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:l AS text[]), CAST(:g AS boolean[]), CAST(:v AS text[])) AS x(a, b, p, l, g, v)', $this->t('review_next'), $this->type),
                    ['t' => $this->tenantKey, 'r' => $this->run, 'w' => $this->model?->version, 'a' => self::literal($a), 'b' => self::literal($b), 'p' => self::literal($p), 'l' => self::literal($l), 'g' => self::literal($g), 'v' => self::literal($prev)],
                );
            }
        });
        $this->stats['edges'] = count(array_filter($pairs, static fn(array $p): bool => $p[3] === 'm'));
        $this->stats['vetoes'] = $vetoCount;
        $this->stats['vetoes_kept'] = count($kept);
        $this->stats['clusters'] = $local;
        $this->stats['clustered_rows'] = count($members);
        $this->stats['largest_cluster'] = $largest;
        $this->stats['histogram'] = array_map(intval(...), array_combine(array_map(strval(...), array_keys($histogram)), $histogram));
        $this->stats['guard_cuts'] = $rejected;
        $this->stats['review'] = count($review);
        $this->stats['decision_conflicts'] = $conflicts;
        $this->stats = array_merge($this->stats, $decisionStats);
        $this->cursor['phase'] = 'swap';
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
        $rows = $this->connection->fetchAll(sprintf(
            'SELECT CAST(d.a AS text) AS a, CAST(d.b AS text) AS b, d.decision, fa.fp IS NULL OR fb.fp IS NULL AS orphan, (d.fp_a IS NOT DISTINCT FROM fa.fp AND d.fp_b IS NOT DISTINCT FROM fb.fp) AS unchanged FROM %s d LEFT JOIN LATERAL (%s) fa ON true LEFT JOIN LATERAL (%s) fb ON true WHERE d.tenant = :t AND NOT EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest IN (%s, %s)) ORDER BY d.a, d.b',
            $this->t('decisions'),
            $this->fingerprintOf('d.a', 'fa'),
            $this->fingerprintOf('d.b', 'fb'),
            $this->t('erased'),
            Fingerprint::digestSql($this->erasureSalt, 'CAST(:ea AS text)', 'CAST(d.a AS text)'),
            Fingerprint::digestSql($this->erasureSalt, 'CAST(:eb AS text)', 'CAST(d.b AS text)'),
        ), ['t' => $this->tenantKey, 'e' => $this->tenantKey, 'ea' => $this->tenantKey, 'eb' => $this->tenantKey] + $this->erasureParams + $this->fingerprintParams('fa') + $this->fingerprintParams('fb'));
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
                if ($this->dedupe->onChange === Dedupe::SUSPEND) {
                    ++$stats['decisions_suspended'];
                    $suspended[$a . "\x1f" . $b] = [$a, $b, $d];
                    continue;
                }
            }
            $applied[$a . "\x1f" . $b] = [$a, $b, $d];
        }

        return [$applied, $suspended, $stats];
    }

    /** The current fingerprint of one row (fp_v1 over Blocking::select()'s columns), as a LATERAL subquery; no row = NULL. */
    public function fingerprintOf(string $id, string $prefix): string
    {
        return $this->fingerprints->sql($id, $prefix);
    }

    /** @return array<string, scalar|null> */
    public function fingerprintParams(string $prefix): array
    {
        return $this->fingerprints->params($prefix, $this->tenantKey);
    }

    // ---------------------------------------------------------------------------------------------------------------------- R swap

    private function swap(): void
    {
        if ($this->options->dryRun) {
            $this->connection->transactional(function (Connection $c): void {
                $this->clearRun($c, $this->run);
                $c->execute(sprintf("UPDATE %s SET status = 'dry_run', finished_at = now(), cursor = '{}', stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r", $this->t('runs')), ['s' => self::encode($this->stats), 't' => $this->tenantKey, 'r' => $this->run]);
            });
            $this->dropRuntime($this->run);
            $this->cursor = ['phase' => 'done'];

            return;
        }
        $next = $this->t('clusters_next');
        $live = $this->t('clusters');
        $this->connection->transactional(function (Connection $c) use ($next, $live): void {
            $c->fetchValue('SELECT pg_advisory_xact_lock(hashtext(:k))', ['k' => DedupeRun::mutationLock($this->profile->name, $this->tenantKey)]);
            $c->execute('SET LOCAL statement_timeout = 0');
            // keys on the block list are never taken in, whenever they were listed (an erasure committed after the key phase read the list,
            // a long transaction, an import): ONE anti-join of the run's output against the current list, no time gate (GDPR review H1)
            $erased = fn(string $column): string => sprintf('EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s)', $this->t('erased'), Fingerprint::digestSql($this->erasureSalt, 'CAST(:f AS text)', 'CAST(' . $column . ' AS text)'));
            $ek = ['e' => $this->tenantKey, 'f' => $this->tenantKey] + $this->erasureParams;
            $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND (%s OR %s)', $this->t('review_next'), $erased('n.a'), $erased('n.b')), ['t' => $this->tenantKey, 'r' => $this->run] + $ek);
            $c->execute(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND (%s OR %s)', $this->t('pairs'), $erased('n.a'), $erased('n.b')), ['t' => $this->tenantKey, 'r' => $this->run] + $ek);
            $gone = $c->fetchAll(sprintf('DELETE FROM %s n WHERE n.tenant = :t AND n.run_id = :r AND %s RETURNING n.local', $next, $erased('n.id')), ['t' => $this->tenantKey, 'r' => $this->run] + $ek);
            if ($gone !== []) {
                // the clusters that held an erased key are merged again without it (a link through the erased person must not survive: H2)
                $this->recluster($c, array_values(array_unique(array_map(static fn(array $r): int => Coerce::int($r['local']), $gone))));
            }

            $this->carryOverIds($c);
            // a pair decided after this run read the decisions is not open any more (a suspended pair stays, unless decided again since)
            $c->execute(
                sprintf('DELETE FROM %1$s n USING %2$s d WHERE n.tenant = :t AND n.run_id = :r AND d.tenant = n.tenant AND d.a = n.a AND d.b = n.b AND (n.previous IS NULL OR d.decided_at >= (SELECT started_at FROM %3$s WHERE tenant = :u AND run_id = :s))', $this->t('review_next'), $this->t('decisions'), $this->t('runs')),
                ['t' => $this->tenantKey, 'r' => $this->run, 'u' => $this->tenantKey, 's' => $this->run],
            );
            $this->auditSuspended($c);
            $this->refreshStats($c, $next);

            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t', $live), ['t' => $this->tenantKey]);
            $c->execute(
                sprintf('INSERT INTO %s (tenant, id, cluster_id, run_id, guard_cut, fp, fp_version) SELECT n.tenant, n.id, n.cluster_id, n.run_id, n.guard_cut, f.fp, %d FROM %s n LEFT JOIN LATERAL (%s) f ON true WHERE n.tenant = :t AND n.run_id = :r', $live, Fingerprint::VERSION, $next, $this->fingerprintOf('n.id', 'f')),
                ['t' => $this->tenantKey, 'r' => $this->run] + $this->fingerprintParams('f'),
            );
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t', $this->t('review')), ['t' => $this->tenantKey]);
            $c->execute(
                sprintf('INSERT INTO %s (tenant, a, b, run_id, probability, levels, weights_version, guard_cut, previous) SELECT tenant, a, b, run_id, probability, levels, weights_version, guard_cut, previous FROM %s WHERE tenant = :t AND run_id = :r', $this->t('review'), $this->t('review_next')),
                ['t' => $this->tenantKey, 'r' => $this->run],
            );
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $next), ['t' => $this->tenantKey, 'r' => $this->run]);
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->t('review_next')), ['t' => $this->tenantKey, 'r' => $this->run]);
            $c->execute(sprintf("UPDATE %s SET status = 'done', finished_at = now(), cursor = '{}', stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r", $this->t('runs')), ['s' => self::encode($this->stats), 't' => $this->tenantKey, 'r' => $this->run]);
        });
        // after the commit: the runtime tables, the pairs of older runs and old run rows go (readers never needed them)
        $this->dropRuntime($this->run);
        $this->connection->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id <> :r', $this->t('pairs')), ['t' => $this->tenantKey, 'r' => $this->run]);
        $this->connection->execute(
            sprintf("DELETE FROM %1\$s WHERE tenant = :t AND status NOT IN ('running', 'failed') AND run_id NOT IN (SELECT run_id FROM %1\$s WHERE tenant = :u ORDER BY run_id DESC LIMIT %2\$d)", $this->t('runs'), DedupeRun::KEEP_RUNS),
            ['t' => $this->tenantKey, 'u' => $this->tenantKey],
        );
        $this->cursor = ['phase' => 'done'];
    }

    /**
     * Each new cluster takes the id of the old cluster it shares the most members with (ties: the older id, then the new cluster's order),
     * each old id at most once; the others get a new id from the sequence. An old id not taken is `merged` into the new cluster holding most
     * of its members, else `gone`. Writes __cluster_ids and the stats ids_kept, ids_new, ids_retired.
     */
    private function carryOverIds(Connection $c): void
    {
        $next = $this->t('clusters_next');
        $overlap = $c->fetchAll(
            sprintf('SELECT n.local, o.cluster_id, count(*) AS n FROM %s n JOIN %s o ON o.tenant = n.tenant AND o.id = n.id WHERE n.tenant = :t AND n.run_id = :r GROUP BY n.local, o.cluster_id', $next, $this->t('clusters')),
            ['t' => $this->tenantKey, 'r' => $this->run],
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
        $locals = array_map(static fn(array $r): int => Coerce::int($r['local']), $c->fetchAll(sprintf('SELECT DISTINCT local FROM %s WHERE tenant = :t AND run_id = :r ORDER BY local', $next), ['t' => $this->tenantKey, 'r' => $this->run]));
        $fresh = array_values(array_filter($locals, static fn(int $l): bool => !isset($assigned[$l])));
        $ids = $fresh === [] ? [] : array_map(static fn(array $r): int => Coerce::int($r['id']), $c->fetchAll(sprintf('SELECT nextval(%s) AS id FROM generate_series(1, %d) ORDER BY 1', 'CAST(' . self::quote($this->t('cluster_seq')) . ' AS regclass)', count($fresh))));
        $new = [];
        foreach ($fresh as $i => $local) {
            $assigned[$local] = $ids[$i];
            $new[] = $ids[$i];
        }
        foreach (array_chunk($assigned, 20000, true) as $chunk) {
            $c->execute(
                sprintf('UPDATE %s n SET cluster_id = m.id FROM unnest(CAST(:l AS int[]), CAST(:i AS bigint[])) AS m(l, id) WHERE n.tenant = :t AND n.run_id = :r AND n.local = m.l', $next),
                ['l' => self::literal(array_keys($chunk)), 'i' => self::literal(array_values($chunk)), 't' => $this->tenantKey, 'r' => $this->run],
            );
        }
        // the old ids that were not carried over: merged into the cluster holding most of their members, else gone
        $successor = [];
        foreach ($candidates as [, $old, $local]) {
            if (!isset($taken[$old]) && !isset($successor[$old])) {
                $successor[$old] = $assigned[$local];
            }
        }
        $old = array_map(static fn(array $r): int => Coerce::int($r['cluster_id']), $c->fetchAll(sprintf('SELECT DISTINCT cluster_id FROM %s WHERE tenant = :t', $this->t('clusters')), ['t' => $this->tenantKey]));
        $retired = array_values(array_filter($old, static fn(int $id): bool => !isset($taken[$id])));
        $ids = $this->t('cluster_ids');
        if ($new !== []) {
            $c->execute(sprintf("INSERT INTO %s (tenant, cluster_id, status) SELECT :t, x, 'active' FROM unnest(CAST(:i AS bigint[])) AS x ON CONFLICT (tenant, cluster_id) DO NOTHING", $ids), ['t' => $this->tenantKey, 'i' => self::literal($new)]);
        }
        if ($retired !== []) {
            $c->execute(
                sprintf("UPDATE %s c SET status = CASE WHEN m.s IS NULL THEN 'gone' ELSE 'merged' END, successor = m.s, changed_at = now() FROM unnest(CAST(:i AS bigint[]), CAST(:s AS bigint[])) AS m(i, s) WHERE c.tenant = :t AND c.cluster_id = m.i", $ids),
                ['i' => self::literal($retired), 's' => self::literal(array_map(static fn(int $id): ?int => $successor[$id] ?? null, $retired)), 't' => $this->tenantKey],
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
        $oldSize = $size($c->fetchAll(sprintf('SELECT cluster_id AS k, count(*) AS n FROM %s WHERE tenant = :t GROUP BY cluster_id', $this->t('clusters')), ['t' => $this->tenantKey]));
        $newSize = $size($c->fetchAll(sprintf('SELECT local AS k, count(*) AS n FROM %s WHERE tenant = :t AND run_id = :r GROUP BY local', $next), ['t' => $this->tenantKey, 'r' => $this->run]));
        $shared = [];
        foreach ($overlap as $r) {
            $shared[Coerce::int($r['cluster_id']) . ':' . Coerce::int($r['local'])] = Coerce::int($r['n']);
        }
        $changed = 0;
        foreach ($taken as $old => $local) {
            $n = $shared[$old . ':' . $local] ?? 0;
            $changed += ($oldSize[$old] ?? 0) !== $n || ($newSize[$local] ?? 0) !== $n ? 1 : 0;
        }
        $this->stats['ids_kept'] = count($taken);
        $this->stats['ids_changed'] = $changed;
        $this->stats['ids_new'] = count($new);
        $this->stats['ids_retired'] = count($retired);
    }

    /**
     * The run's numbers again from what the swap puts live: the erasure filter and the re-clustering at the swap (and a pair decided since)
     * changed clusters, edges and the open queue after the cluster phase counted them (GDPR review LOW).
     */
    private function refreshStats(Connection $c, string $next): void
    {
        $t = ['t' => $this->tenantKey, 'r' => $this->run];
        $histogram = [];
        $rows = 0;
        foreach ($c->fetchAll(sprintf('SELECT size, count(*) AS n FROM (SELECT count(*) AS size FROM %s WHERE tenant = :t AND run_id = :r GROUP BY local) q GROUP BY size ORDER BY size', $next), $t) as $row) {
            $size = Coerce::int($row['size']);
            $histogram[(string) $size] = Coerce::int($row['n']);
            $rows += $size * Coerce::int($row['n']);
        }
        $this->stats['clusters'] = array_sum($histogram);
        $this->stats['clustered_rows'] = $rows;
        $this->stats['largest_cluster'] = $histogram === [] ? 0 : max(array_map(intval(...), array_keys($histogram)));
        $this->stats['histogram'] = $histogram;
        $this->stats['edges'] = Coerce::int($c->fetchValue(sprintf("SELECT count(*) FROM %s WHERE tenant = :t AND run_id = :r AND verdict = 'm'", $this->t('pairs')), $t));
        $this->stats['review'] = Coerce::int($c->fetchValue(sprintf('SELECT count(*) FROM %s WHERE tenant = :t AND run_id = :r', $this->t('review_next')), $t));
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
        $next = $this->t('clusters_next');
        $t = ['t' => $this->tenantKey, 'r' => $this->run];
        $fresh = Coerce::int($c->fetchValue(sprintf('SELECT coalesce(max(local), 0) + 1 FROM %s WHERE tenant = :t AND run_id = :r', $next), $t));
        [$applied] = $this->decisions();
        foreach ($locals as $local) {
            $members = array_map(static fn(array $r): string => Coerce::str($r['k']), $c->fetchAll(sprintf('SELECT CAST(id AS text) AS k FROM %s WHERE tenant = :t AND run_id = :r AND local = :l ORDER BY id', $next), $t + ['l' => $local]));
            $in = array_flip($members);
            $edges = $vetoes = [];
            foreach ($c->fetchAll(sprintf("SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v FROM %s WHERE tenant = :t AND run_id = :r AND verdict IN ('m', 'v') AND a = ANY(CAST(:ma AS %s[])) AND b = ANY(CAST(:mb AS %s[])) ORDER BY a, b", $this->t('pairs'), $this->type, $this->type), $t + ['ma' => self::literal($members), 'mb' => self::literal($members)]) as $row) {
                $pair = [Coerce::str($row['a']), Coerce::str($row['b']), Coerce::float($row['p'])];
                if ($row['v'] === 'm') {
                    $edges[] = $pair;
                } else {
                    $vetoes[] = $pair;
                }
            }
            $decided = array_values(array_filter($applied, static fn(array $d): bool => isset($in[$d[0]], $in[$d[1]])));
            $result = ConstrainedMerge::run($members, $edges, $vetoes, $decided, $this->dedupe->maxClusterSize);
            $parts = $result->clusters;
            usort($parts, static fn(array $x, array $y): int => count($y) <=> count($x));
            $placed = $parts === [] ? [] : array_merge(...$parts);
            $alone = array_values(array_diff($members, $placed));
            if ($alone !== []) {
                $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:g AS %s[]))', $next, $this->type), $t + ['g' => self::literal($alone)]);
            }
            foreach (array_slice($parts, 1) as $part) {
                $c->execute(sprintf('UPDATE %s SET local = :n WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:p AS %s[]))', $next, $this->type), $t + ['n' => $fresh++, 'p' => self::literal($part)]);
            }
            $cut = [];
            foreach ($result->rejected as [$a, $b]) {
                $cut[$a] = $cut[$b] = true;
            }
            if ($cut !== []) {
                $c->execute(sprintf('UPDATE %s SET guard_cut = true WHERE tenant = :t AND run_id = :r AND id = ANY(CAST(:p AS %s[]))', $next, $this->type), $t + ['p' => self::literal(array_map(strval(...), array_keys($cut)))]);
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
                $this->t('review_next'),
                $this->t('decisions'),
                $this->t('review'),
            ),
            ['t' => $this->tenantKey, 'r' => $this->run],
        );
        foreach ($rows as $row) {
            AuditChain::append($c, $this->t('decision_log'), $this->dedupe->auditChain, $this->tenantKey, 'suspend', Coerce::str($row['a']), Coerce::str($row['b']), $this->type, null, Coerce::str($row['previous']), $row['decision_id'] === null ? null : Coerce::int($row['decision_id']), 'system:dedupe', 'command', false);
        }
        $this->stats['decisions_suspended_new'] = count($rows);
    }

    // -------------------------------------------------------------------------------------------------------------------- helpers

    private function abort(int $run): void
    {
        $this->connection->transactional(function (Connection $c) use ($run): void {
            $this->clearRun($c, $run);
            $c->execute(sprintf("UPDATE %s SET status = 'aborted', finished_at = now(), cursor = '{}' WHERE tenant = :t AND run_id = :r", $this->t('runs')), ['t' => $this->tenantKey, 'r' => $run]);
        });
        $this->dropRuntime($run);
    }

    private function clearRun(Connection $c, int $run): void
    {
        foreach (['pairs', 'clusters_next', 'review_next'] as $table) {
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->t($table)), ['t' => $this->tenantKey, 'r' => $run]);
        }
    }

    private function dropRuntime(int $run): void
    {
        $this->connection->execute(sprintf('DROP TABLE IF EXISTS %s, %s, %s', $this->t('keys_' . $run), $this->t('cand_' . $run), $this->t('veto_' . $run)));
    }

    private function t(string $object): string
    {
        return $this->names->linkageDedupe($this->profile->name, $object);
    }

    /** The tenant condition on the sidecar, with its own parameter name (one per occurrence). */
    private function tenantWhere(string $alias, string $param): string
    {
        return $this->tenant === null || $this->index->tenant === null ? 'TRUE' : sprintf('%s%s = :%s_tn', $alias, FilterCompiler::column($this->index->tenant), $param);
    }

    /** @return array<string, scalar|null> */
    private function tenantParams(string $param): array
    {
        return $this->tenant === null || $this->index->tenant === null ? [] : [$param . '_tn' => $this->tenant];
    }

    /**
     * A row's compared values, as the trainer reads them (trimmed, empty = null).
     *
     * @param array<string, mixed> $row
     *
     * @return array{array<string, ?string>, array<string, ?string>}
     */
    private function record(array $row, string $prefix): array
    {
        $text = static function (mixed $value): ?string {
            $text = $value === null ? null : trim(Coerce::str($value));

            return $text === '' ? null : $text;
        };

        return [
            array_map(static fn(string $c): ?string => $text($row[$prefix . $c] ?? null), $this->columns),
            array_map(static fn(string $c): ?string => $text($row[$prefix . $c] ?? null), $this->alt),
        ];
    }

    private function tick(string $phase, int $done): void
    {
        if ($this->progress !== null) {
            ($this->progress)($phase, $done);
        }
    }

    private function saveCursor(Connection $c): void
    {
        $c->execute(sprintf('UPDATE %s SET cursor = CAST(:c AS jsonb) WHERE tenant = :t AND run_id = :r', $this->t('runs')), ['c' => self::encode($this->cursor), 't' => $this->tenantKey, 'r' => $this->run]);
    }

    private function save(): void
    {
        if (($this->cursor['phase'] ?? null) === 'done') {
            $this->connection->execute(sprintf('UPDATE %s SET stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r', $this->t('runs')), ['s' => self::encode($this->stats), 't' => $this->tenantKey, 'r' => $this->run]);

            return;
        }
        $this->connection->execute(sprintf('UPDATE %s SET cursor = CAST(:c AS jsonb), stats = CAST(:s AS jsonb) WHERE tenant = :t AND run_id = :r', $this->t('runs')), ['c' => self::encode($this->cursor), 's' => self::encode($this->stats), 't' => $this->tenantKey, 'r' => $this->run]);
    }

    /** @param array<array-key, mixed> $value */
    private static function encode(array $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string, mixed> */
    private static function decode(string $json): array
    {
        $value = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        return is_array($value) ? array_filter($value, static fn(int|string $k): bool => is_string($k), \ARRAY_FILTER_USE_KEY) : [];
    }

    /**
     * A PostgreSQL array literal of scalars and NULLs (bound as one parameter, cast in the statement).
     *
     * @param array<array-key, mixed> $values
     */
    private static function literal(array $values): string
    {
        return '{' . implode(',', array_map(static fn(mixed $v): string => match (true) {
            $v === null => 'NULL',
            is_bool($v) => $v ? 't' : 'f',
            is_int($v) => (string) $v,
            is_float($v) => sprintf('%.17g', $v),
            default => '"' . addcslashes(Coerce::str($v), '"\\') . '"',
        }, array_values($values))) . '}';
    }

    private static function quote(string $qualified): string
    {
        return "'" . str_replace("'", "''", $qualified) . "'";
    }
}
