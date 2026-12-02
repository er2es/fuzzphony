<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Exception\DedupeRefused;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\LevelCodec;
use Fuzzphony\RecordLinkage\Scoring\ScoringPolicy;
use Fuzzphony\RecordLinkage\Scoring\VerdictCode;
use Fuzzphony\RecordLinkage\Store\PgArray;

/** @internal The S phase of a dedupe run: streams the candidate pairs, compares and scores them through the ScoringPolicy, stores matches and review pairs and keeps the vetoes. */
final class ScorePhase
{
    /** The minimum of compared fields present on both sides for a pair to be an edge (a row of empty fields never links two entities). */
    public const int MIN_PRESENT = 2;

    public function __construct(private readonly RunContext $x) {}

    public function run(): void
    {
        if ($this->x->options->workers > 1) {
            $this->runParallel();

            return;
        }
        $this->prepare();
        if ($this->x->cursor['at'] === null) {
            // a scoring batch commits with its cursor, so no pair of this run lies beyond it; a run restarted at this phase starts clean
            $this->clean();
            $this->x->dropParts();
        }
        $this->stream(null);
        $this->finish($this->x->cursor);
    }

    /** The child process of a parallel run: scores one partition (the parent has set the run and its partition table up). */
    public function runPart(ScorePartition $part): void
    {
        $this->prepare();
        $row = $this->x->connection->fetchAll(sprintf('SELECT done, CAST(cursor AS text) AS cursor FROM %s WHERE part = :p AND of = :o', $this->x->t('parts_' . $this->x->run)), ['p' => $part->part, 'o' => $part->of])[0] ?? null;
        if ($row === null) {
            throw new DedupeRefused(sprintf('Score partition %s of the run is not set up: the run was restarted meanwhile.', $part->spec()));
        }
        if ($row['done'] === true) {
            return;
        }
        $this->x->cursor = RunContext::decode(Coerce::str($row['cursor']));
        $this->stream($part);
        $this->x->connection->execute(sprintf('UPDATE %s SET done = true, cursor = CAST(:c AS jsonb) WHERE part = :p', $this->x->t('parts_' . $this->x->run)), ['c' => RunContext::encode($this->x->cursor), 'p' => $part->part]);
    }

    private function runParallel(): void
    {
        $command = $this->x->options->workerCommand ?? throw new DedupeRefused('workers > 1 without a worker command.');
        $of = $this->x->options->workers;
        $this->prepare();
        $parts = $this->x->t('parts_' . $this->x->run);
        $have = $this->x->count($parts) === $of
            && Coerce::int($this->x->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE of = :o', $parts), ['o' => $of])) === $of
            && $this->x->cursor['at'] === null;
        if (!$have) {
            // a first scoring, or one started serially or with another worker count: start clean (nothing of it is kept)
            $this->clean();
            $this->x->dropParts();
            $this->x->connection->execute(sprintf('CREATE TABLE %s (part int PRIMARY KEY, of int NOT NULL, done boolean NOT NULL DEFAULT false, cursor jsonb NOT NULL)', $parts));
            $this->x->connection->execute(
                sprintf('INSERT INTO %s (part, of, cursor) SELECT g, :o, CAST(:c AS jsonb) FROM generate_series(0, :n) g', $parts),
                ['o' => $of, 'c' => RunContext::encode(['at' => null, 'scored' => 0, 'stored' => 0, 'vetoed' => 0, 'unprobed' => 0, 'thin' => 0]), 'n' => $of - 1],
            );
        }
        $this->x->save(); // the children read the run's phase and weights version from the ledger
        $open = array_map(
            static fn(array $r): int => Coerce::int($r['part']),
            $this->x->connection->fetchAll(sprintf('SELECT part FROM %s WHERE NOT done ORDER BY part', $parts)),
        );
        if ($open !== []) {
            ScoreWorkers::run($open, $of, $command, fn() => $this->x->tick('score', $this->x->partsSum('scored')));
        }
        if (Coerce::int($this->x->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE NOT done', $parts))) !== 0) {
            throw new DedupeRefused('A scoring worker ended without finishing its partition.');
        }
        $total = [];
        foreach (['scored', 'stored', 'vetoed', 'unprobed', 'thin'] as $counter) {
            $total[$counter] = $this->x->partsSum($counter);
        }
        $this->x->tick('score', $total['scored']);
        $this->finish($total);
    }

    /** The veto table (UNLOGGED: most of the scored pairs and only the few inside a component matter until clustering). */
    private function prepare(): void
    {
        $this->x->connection->execute(sprintf("CREATE UNLOGGED TABLE IF NOT EXISTS %s (tenant text NOT NULL DEFAULT '', a %2\$s NOT NULL, b %2\$s NOT NULL, probability real NOT NULL, levels smallint[] NOT NULL)", $this->x->t('veto_' . $this->x->run), $this->x->type));
    }

    private function clean(): void
    {
        $this->x->connection->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r', $this->x->t('pairs')), ['t' => $this->x->tenantKey, 'r' => $this->x->run]);
        $this->x->connection->execute(sprintf('TRUNCATE %s', $this->x->t('veto_' . $this->x->run)));
    }

    /** Scores the candidate pairs in key order (all, or one partition), batch by batch; each batch commits with its cursor. */
    private function stream(?ScorePartition $part): void
    {
        \assert($this->x->model !== null);
        $cand = $this->x->t('cand_' . $this->x->run);
        $pairs = $this->x->t('pairs');
        $thresholds = $this->x->profile->thresholds;
        $policy = new ScoringPolicy($this->x->profile, $this->x->model->model, $thresholds); // the same rules as a lookup: a cap / floor holds here too
        $codec = LevelCodec::of($this->x->comparators);
        $fields = $this->x->profile->fields();
        $veto = $this->x->t('veto_' . $this->x->run);
        $partition = $part === null ? '' : ' AND ' . $part->condition('a');
        while (true) {
            $params = ['t' => $this->x->tenantKey] + $this->x->tenantParams('x') + $this->x->tenantParams('y');
            $after = '';
            if (is_array($this->x->cursor['at'])) {
                $after = sprintf(' AND (a, b) > (CAST(:la AS %1$s), CAST(:lb AS %1$s))', $this->x->type);
                $params['la'] = Coerce::str($this->x->cursor['at'][0]);
                $params['lb'] = Coerce::str($this->x->cursor['at'][1]);
            }
            $rows = $this->x->connection->fetchAll(sprintf(
                'SELECT CAST(c.a AS text) AS ka, CAST(c.b AS text) AS kb, x.*, y.* FROM (SELECT a, b FROM %s WHERE tenant = :t%s%s ORDER BY a, b LIMIT %d) c LEFT JOIN LATERAL (%s) x ON true LEFT JOIN LATERAL (%s) y ON true ORDER BY c.a, c.b',
                $cand,
                $after,
                $partition,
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
            $this->x->connection->transactional(function (Connection $c) use ($pairs, $out, $veto, $vetoes, $part): void {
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
                if ($part === null) {
                    $this->x->saveCursor($c);
                } else {
                    $c->execute(sprintf('UPDATE %s SET cursor = CAST(:c AS jsonb) WHERE part = :p', $this->x->t('parts_' . $this->x->run)), ['c' => RunContext::encode($this->x->cursor), 'p' => $part->part]);
                }
            });
            $this->x->tick('score', Coerce::int($this->x->cursor['scored']));
        }
    }

    /** @param array<string, mixed> $totals the counters of the whole scoring */
    private function finish(array $totals): void
    {
        foreach (['scored', 'stored', 'vetoed', 'unprobed', 'thin'] as $counter) {
            $this->x->stats['pairs_' . $counter] = Coerce::int($totals[$counter] ?? 0);
        }
        $this->x->cursor = ['phase' => 'cluster', 'rows' => $this->x->cursor['rows'], 'keys' => $this->x->cursor['keys'], 'cand' => $this->x->cursor['cand'], 'vetoed' => Coerce::int($totals['vetoed'] ?? 0), 'rules' => $this->x->cursor['rules'] ?? null];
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
}
