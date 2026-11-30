<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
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
}
