<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Incremental;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Dedupe\ConstrainedMerge;
use Fuzzphony\RecordLinkage\Dedupe\DecisionFilter;
use Fuzzphony\RecordLinkage\Dedupe\EdgeScoring;
use Fuzzphony\RecordLinkage\Dedupe\Fingerprint;
use Fuzzphony\RecordLinkage\Dedupe\ReclusterPlan;
use Fuzzphony\RecordLinkage\Dedupe\RunContext;
use Fuzzphony\RecordLinkage\Lookup\Blocking;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Scoring\LevelCodec;
use Fuzzphony\RecordLinkage\Store\LinkageTables;
use Fuzzphony\RecordLinkage\Store\PgArray;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) Makes linkage consistent with ONE current sidecar row at a time (incremental spec 3): the caller holds the mutation lock of the
 * profile and tenant and runs this inside one transaction, so a swap, a forget or a decision never interleaves with an event.
 *
 *   1 read     the row's compared columns and fingerprint (system, every comparator); gone or on the erasure block list = the delete path
 *   2 skip     the ledger holds the same fingerprint: nothing changed that linkage compares (idempotence: the same row twice is a no-op)
 *   3 edges    the lookup statement (Blocking) finds candidates; every pair is scored by EdgeScoring, the one scorer of the batch run too (lower key
 *              = probe); K's old pairs are replaced (origin `i`, the active weights version)
 *   4 cluster  the neighbourhood (K's cluster, the clusters of its match partners, K, the partners) goes through ConstrainedMerge with the stored edges,
 *              vetoes and the decisions that apply: the batch's cluster function on a subset; IdMapping gives each part its stable id
 *   5 write    members, cluster ids, the review queue of K and the guard cuts of the neighbourhood, the ledger row, the membership log
 *
 * An edge set found this way can hold pairs a batch (its own blocking) would not find, and the neighbourhood sees only its own edges: the next batch
 * run reconciles both (documented order effects).
 */
final readonly class EventProcessor
{
    private LinkageTables $tables;
    private Blocking $blocking;
    private EdgeScoring $scoring;
    /** @var list<string> */
    private array $fields;
    /** @var list<string> the alsoAgainst fields of the profile (accepted as probe keys for the candidate statement) */
    private array $also;

    public function __construct(private RunContext $x, private Weights $weights)
    {
        $this->tables = new LinkageTables($x->names, $x->profile, $x->index);
        $this->blocking = new Blocking($x->index, $x->names, $x->profile, $x->pack);
        $this->scoring = new EdgeScoring($x->profile, $x->dedupe, $weights->model, $x->comparators, $x->pack);
        $this->fields = $x->profile->fields();
        $this->also = array_values(array_filter(array_map(static fn($c): ?string => $c->alsoAgainst, $x->profile->compare), static fn(?string $a): bool => $a !== null));
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, int> how many keys ended as new, update, recheck, delete, unchanged
     */
    public function process(Connection $c, array $keys): array
    {
        $live = $this->liveRun($c);
        $counts = ['new' => 0, 'update' => 0, 'recheck' => 0, 'delete' => 0, 'unchanged' => 0, 'absent' => 0];
        foreach ($keys as $key) {
            ++$counts[$this->one($c, $live, $key)];
        }

        return $counts;
    }

    /**
     * The run the live pairs and members belong to: the last completed run; the first event of a tenant without one opens a (done) run of kind incremental.
     * The same statement sets the lookup's trigram threshold for the transaction (one round trip less per call).
     */
    private function liveRun(Connection $c): int
    {
        $run = $c->fetchAll(
            sprintf("SELECT max(run_id) AS run, set_config('pg_trgm.word_similarity_threshold', :s, true) AS threshold FROM %s WHERE tenant = :t AND status = 'done'", $this->x->t('runs')),
            ['t' => $this->x->tenantKey, 's' => (string) Blocking::TEXT_SIMILARITY],
        )[0]['run'] ?? null;
        if ($run !== null) {
            return Coerce::int($run);
        }

        return Coerce::int($c->fetchValue(
            sprintf("INSERT INTO %s (tenant, kind, weights_version, watermark, status, finished_at) VALUES (:t, 'incremental', :w, now(), 'done', now()) RETURNING run_id", $this->x->t('runs')),
            ['t' => $this->x->tenantKey, 'w' => $this->weights->version],
        ));
    }

    /** @return 'new'|'update'|'recheck'|'delete'|'unchanged'|'absent' */
    private function one(Connection $c, int $live, string $key): string
    {
        $row = $this->read($c, $key);
        if ($row === null) {
            $held = $c->fetchValue(sprintf('SELECT EXISTS (SELECT 1 FROM %s WHERE tenant = :t AND id = %s)', $this->x->t('rows'), $this->tables->keyExpr('k')), ['t' => $this->x->tenantKey, 'k' => $key]) === true;

            return $this->delete($c, $live, $key, $held) ? 'delete' : 'absent';
        }
        $fp = Coerce::str($row['fph']);
        if ($row['led'] === true && $row['lfp'] === $fp) {
            return 'unchanged';
        }
        $event = $row['led'] !== true ? 'new' : ($row['lfp'] === null ? 'recheck' : 'update');

        [$values, $alt] = $this->x->record($row, '');
        $edges = $this->edges($c, $live, $key, $values, $alt);
        $this->replaceEdges($c, $live, $key, $edges);
        $partners = [];
        foreach ($edges as [$a, $b, , $verdict]) {
            if ($verdict === 'm') {
                $partners[] = $a === $key ? $b : $a;
            }
        }
        // a same decision pulls its other end in too, even when the pair has no match edge (a review-band pair someone decided); one statement
        // returns those ends and the rows of every cluster the key, its match partners and those ends are in
        $members = [$key, ...$partners];
        foreach ($c->fetchAll(
            sprintf(
                "WITH d AS (SELECT CAST(CASE WHEN a = %3\$s THEN b ELSE a END AS text) AS k FROM %4\$s WHERE tenant = :t AND decision = 's' AND (a = %3\$s OR b = %3\$s)),
                 c AS (SELECT cluster_id FROM %1\$s WHERE tenant = :u AND id = ANY(CAST(:ids AS %2\$s[]) || ARRAY(SELECT CAST(d.k AS %2\$s) FROM d)))
                 SELECT k FROM d UNION SELECT CAST(id AS text) FROM %1\$s WHERE tenant = :v AND cluster_id IN (SELECT cluster_id FROM c)",
                $this->x->t('clusters'),
                $this->tables->keyType(),
                $this->tables->keyExpr('k'),
                $this->x->t('decisions'),
            ),
            ['t' => $this->x->tenantKey, 'u' => $this->x->tenantKey, 'v' => $this->x->tenantKey, 'k' => $key, 'ids' => PgArray::of($members)],
        ) as $r) {
            $members[] = Coerce::str($r['k']);
        }
        $outcome = $this->recluster($c, $live, array_values(array_unique($members)), $key, $event, null);
        $this->reviewOf($c, $live, $key, $edges, $outcome);
        $c->execute(
            sprintf("INSERT INTO %s (tenant, id, fp, fp_version, seen_at) VALUES (:t, %s, decode(:fp, 'hex'), %d, now()) ON CONFLICT (tenant, id) DO UPDATE SET fp = EXCLUDED.fp, fp_version = EXCLUDED.fp_version, seen_at = now()", $this->x->t('rows'), $this->tables->keyExpr('k'), Fingerprint::VERSION),
            ['t' => $this->x->tenantKey, 'k' => $key, 'fp' => $fp],
        );

        return $event;
    }

    /**
     * The current row of a key as system: the compared columns and fp__; null when it is gone or its key is on the erasure block list.
     *
     * @return array<string, mixed>|null
     */
    private function read(Connection $c, string $key): ?array
    {
        $sql = sprintf(
            "SELECT r.*, encode(r.fp__, 'hex') AS fph, l.led, l.lfp FROM (%s) r CROSS JOIN LATERAL (SELECT EXISTS (SELECT 1 FROM %s w WHERE w.tenant = :lt AND w.id = %s) AS led, (SELECT encode(w.fp, 'hex') FROM %s w WHERE w.tenant = :lu AND w.id = %s) AS lfp) l WHERE NOT EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s)",
            $this->x->fingerprints->rowSql($this->tables->keyExpr('k'), 'f'),
            $this->x->t('rows'),
            $this->tables->keyExpr('k'),
            $this->x->t('rows'),
            $this->tables->keyExpr('k'),
            $this->x->t('erased'),
            Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:ef AS text)', 'r.k'),
        );

        return $c->fetchAll($sql, ['k' => $key, 'lt' => $this->x->tenantKey, 'lu' => $this->x->tenantKey, 'e' => $this->x->tenantKey, 'ef' => $this->x->tenantKey] + $this->x->erasureParams + $this->x->fingerprints->params('f', $this->x->tenantKey))[0] ?? null;
    }

    /**
     * The scored pairs of the row with the lookup's candidates: [a, b, probability, verdict (m, r, v), levels literal], a < b in key order.
     *
     * @param array<string, ?string> $values
     * @param array<string, ?string> $alt
     *
     * @return list<array{string, string, float, string, string}>
     */
    private function edges(Connection $c, int $live, string $key, array $values, array $alt): array
    {
        $own = $this->scoring->probe($values);
        $candidates = $this->candidates($c, $key, $values, $alt) + $this->partners($c, $live, $key);
        if ($candidates === []) {
            return [];
        }
        $meta = [];
        foreach ($c->fetchAll(
            sprintf(
                'SELECT u AS k, (%1$s < %2$s) AS lt, EXISTS (SELECT 1 FROM %3$s e WHERE e.tenant = :e AND e.digest = %4$s) AS erased FROM unnest(CAST(:ids AS text[])) AS u',
                $this->tables->cast('u'),
                $this->tables->cast(':k'),
                $this->x->t('erased'),
                Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:ef AS text)', 'u'),
            ),
            ['ids' => PgArray::of(array_keys($candidates)), 'k' => $key, 'e' => $this->x->tenantKey, 'ef' => $this->x->tenantKey] + $this->x->erasureParams,
        ) as $r) {
            $meta[Coerce::str($r['k'])] = [$r['lt'] === true, $r['erased'] === true];
        }
        $out = [];
        ksort($candidates, \SORT_STRING);
        foreach ($candidates as $other => $row) {
            [$lower, $erased] = $meta[(string) $other] ?? [false, true];
            if ($erased) {
                continue; // a forgotten key never enters
            }
            [$cv, $ca] = $this->x->record($row, '');
            if ($lower) {
                $probe = $this->scoring->probe($cv);
                [$a, $b] = [(string) $other, $key];
                $scored = $probe === null ? null : $this->scoring->score($probe, $values, $alt);
            } else {
                [$a, $b] = [$key, (string) $other];
                $scored = $own === null ? null : $this->scoring->score($own, $cv, $ca);
            }
            if ($scored === null) {
                continue; // @codeCoverageIgnore
            }
            [$p, $verdict, $levels, $present] = $scored;
            $kind = $this->scoring->kind($verdict, $p, $present);
            if ($kind === 'veto' || $kind === 'edge') {
                $out[] = [$a, $b, $p, $verdict, LevelCodec::literal($levels)];
            }
        }

        return $out;
    }

    /**
     * The rows the key already has a stored pair with (the other side's blocking may have found it): they are scored again with the key's new values, so a pair
     * only the other row's lookup knew is kept or dropped by its score, never lost to the replacement of the key's pairs.
     *
     * @return array<string, array<string, mixed>> key => the row's compared columns
     */
    private function partners(Connection $c, int $live, string $key): array
    {
        $found = [];
        foreach ($c->fetchAll(
            sprintf(
                'SELECT %s FROM %s s WHERE %s AND s.id IN (SELECT CASE WHEN p.a = %4$s THEN p.b ELSE p.a END FROM %5$s p WHERE p.tenant = :pt AND p.run_id = :pr AND (p.a = %4$s OR p.b = %4$s))',
                $this->x->select,
                $this->x->names->sidecar($this->x->index),
                $this->x->tenantWhere('s.', 't'),
                $this->tables->keyExpr('k'),
                $this->x->t('pairs'),
            ),
            ['pt' => $this->x->tenantKey, 'pr' => $live, 'k' => $key] + $this->x->tenantParams('t'),
        ) as $row) {
            $found[Coerce::str($row['k'])] = $row;
        }

        return $found;
    }

    /**
     * The rows the lookup's blocking finds for the row's values, the row itself excluded (key => the statement's row).
     *
     * @param array<string, ?string> $values
     * @param array<string, ?string> $alt
     *
     * @return array<string, array<string, mixed>>
     */
    private function candidates(Connection $c, string $key, array $values, array $alt): array
    {
        $input = array_filter($values, static fn(?string $v): bool => $v !== null);
        foreach ($this->x->profile->compare as $field => $spec) {
            if ($spec->alsoAgainst !== null && ($alt[$field] ?? null) !== null) {
                $input[$spec->alsoAgainst] = $alt[$field];
            }
        }
        try {
            $probe = Probe::of($this->x->profile, $this->fields, $this->x->pack, $input, $this->also);
            // a probe with nothing usable to ask: the key has no candidates
            // @codeCoverageIgnoreStart
        } catch (InvalidQuery) {
            return [];
        }
        // @codeCoverageIgnoreEnd
        $statement = $this->blocking->statement($probe, $this->fields, null, $this->x->tenant, $this->x->profile->candidates);
        if ($statement === null) {
            return [];
        }
        $found = [];
        foreach ($c->fetchAll($statement['sql'], $statement['params']) as $row) {
            if (Coerce::int($row['rn']) > $this->x->profile->candidates) {
                continue; // @codeCoverageIgnore
            }
            $other = Coerce::str($row['k']);
            if ($other !== $key) {
                $found[$other] ??= $row;
            }
        }

        return $found;
    }

    /**
     * The key's pairs of the live run are replaced by the new ones (two statements: a delete and an insert of the same key in one statement would depend on the order PostgreSQL runs them in).
     *
     * @param list<array{string, string, float, string, string}> $edges
     */
    private function replaceEdges(Connection $c, int $live, string $key, array $edges): void
    {
        $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND run_id = :r AND (a = %2$s OR b = %2$s)', $this->x->t('pairs'), $this->tables->keyExpr('k')), ['t' => $this->x->tenantKey, 'r' => $live, 'k' => $key]);
        if ($edges === []) {
            return;
        }
        $c->execute(
            sprintf('INSERT INTO %1$s (tenant, a, b, run_id, probability, verdict, levels, weights_version, origin) SELECT :t, CAST(x.a AS %2$s), CAST(x.b AS %2$s), :r, x.p, x.v, CAST(x.l AS smallint[]), :w, \'i\' FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:v AS text[]), CAST(:l AS text[])) AS x(a, b, p, v, l)', $this->x->t('pairs'), $this->tables->keyType()),
            ['t' => $this->x->tenantKey, 'r' => $live, 'w' => $this->weights->version, 'a' => PgArray::of(array_column($edges, 0)), 'b' => PgArray::of(array_column($edges, 1)), 'p' => PgArray::of(array_column($edges, 2)), 'v' => PgArray::of(array_column($edges, 3)), 'l' => PgArray::of(array_column($edges, 4))],
        );
    }

    /** The source row is gone (or erased): its pairs, review entries and ledger row go, its former cluster is merged again without it. @return bool whether linkage held anything of it */
    private function delete(Connection $c, int $live, string $key, bool $ledger): bool
    {
        $t = ['t' => $this->x->tenantKey, 'k' => $key];
        $old = $c->fetchValue(sprintf('SELECT cluster_id FROM %s WHERE tenant = :t AND id = %s', $this->x->t('clusters'), $this->tables->keyExpr('k')), $t);
        $either = sprintf('tenant = :t AND (a = %1$s OR b = %1$s)', $this->tables->keyExpr('k'));
        $gone = $c->execute(sprintf('DELETE FROM %s WHERE %s', $this->x->t('pairs'), $either), $t);
        $gone += $c->execute(sprintf('DELETE FROM %s WHERE %s', $this->x->t('review'), $either), $t);
        $gone += $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND id = %s', $this->x->t('rows'), $this->tables->keyExpr('k')), $t);
        $members = [];
        if ($old !== null) {
            foreach ($c->fetchAll(sprintf('SELECT CAST(id AS text) AS k FROM %s WHERE tenant = :t AND cluster_id = :c AND id <> %s', $this->x->t('clusters'), $this->tables->keyExpr('k')), $t + ['c' => Coerce::int($old)]) as $r) {
                $members[] = Coerce::str($r['k']);
            }
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND id = %s', $this->x->t('clusters'), $this->tables->keyExpr('k')), $t);
            $gone += 1;
        }
        // a key on the block list leaves no trail either (the log names rows, so a forgotten one is removed from it)
        $listed = $c->fetchValue(sprintf('SELECT EXISTS (SELECT 1 FROM %s e WHERE e.tenant = :e AND e.digest = %s)', $this->x->t('erased'), Fingerprint::digestSql($this->x->erasureSalt, 'CAST(:ef AS text)', 'CAST(:k AS text)')), ['e' => $this->x->tenantKey, 'ef' => $this->x->tenantKey, 'k' => $key] + $this->x->erasureParams) === true;
        if ($listed) {
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND (id = %2$s OR other = %2$s)', $this->x->t('membership_log'), $this->tables->keyExpr('k')), $t); // @codeCoverageIgnore
        }
        if ($old !== null) {
            $this->recluster($c, $live, $members, null, 'delete', $key, Coerce::int($old));
            $c->execute(sprintf('UPDATE %s SET changed_at = now() WHERE tenant = :t AND cluster_id = :c', $this->x->t('cluster_ids')), ['t' => $this->x->tenantKey, 'c' => Coerce::int($old)]);
        }

        return $ledger || $gone > 0;
    }

    /**
     * The neighbourhood once more through ConstrainedMerge over its stored edges and vetoes (the live run's) and the decisions that apply; writes the
     * members, the cluster ids and the membership log.
     *
     * @param list<string> $unsorted the rows of the neighbourhood
     *
     * @return array{list<array{string, string, float}>, array<string, array{string, string, 's'|'d'}>, array<string, array{string, string, 's'|'d'}>, array<string, string>, list<string>} the rejected edges (guard cuts), the applied and the suspended decisions among the rows, the levels per pair, the rows
     */
    private function recluster(Connection $c, int $live, array $unsorted, ?string $focus, string $event, ?string $deleted = null, ?int $deletedFrom = null): array
    {
        $tt = ['t' => $this->x->tenantKey];
        // an event of a row with no match partner and no cluster (a cluster has two rows at least): no stored edge, no old id, nothing to order
        $trivial = $focus !== null && count($unsorted) < 2;
        $members = $trivial ? $unsorted : array_map(
            static fn(array $r): string => Coerce::str($r['k']),
            $c->fetchAll(sprintf('SELECT u AS k FROM unnest(CAST(:m AS text[])) AS u ORDER BY %s', $this->tables->cast('u')), ['m' => PgArray::of($unsorted)]),
        );
        $in = fn(string $p): string => sprintf('= ANY(CAST(:%s AS %s[]))', $p, $this->tables->keyType());
        $list = PgArray::of($members);
        $oldOf = [];
        $oldMembers = [];
        $edges = $vetoes = [];
        $levelsOf = [];
        foreach ($trivial ? [] : $c->fetchAll(sprintf('SELECT CAST(id AS text) AS k, cluster_id FROM %s WHERE tenant = :t AND id %s', $this->x->t('clusters'), $in('m')), $tt + ['m' => $list]) as $r) {
            $oldOf[Coerce::str($r['k'])] = Coerce::int($r['cluster_id']);
            $oldMembers[Coerce::int($r['cluster_id'])][] = Coerce::str($r['k']);
        }
        foreach ($trivial ? [] : $c->fetchAll(
            sprintf("SELECT CAST(a AS text) AS a, CAST(b AS text) AS b, probability AS p, verdict AS v, CAST(levels AS text) AS l FROM %s WHERE tenant = :t AND run_id = :r AND verdict IN ('m', 'v') AND a %s AND b %s ORDER BY a, b", $this->x->t('pairs'), $in('ma'), $in('mb')),
            $tt + ['r' => $live, 'ma' => $list, 'mb' => $list],
        ) as $r) {
            $pair = [Coerce::str($r['a']), Coerce::str($r['b']), Coerce::float($r['p'])];
            $levelsOf[$pair[0] . "\x1f" . $pair[1]] = Coerce::str($r['l']);
            if ($r['v'] === 'm') {
                $edges[] = $pair;
            } else {
                $vetoes[] = $pair;
            }
        }
        [$applied, $suspended] = $this->decisions($c, $list);
        $result = ConstrainedMerge::run($members, $edges, $vetoes, array_values($applied), $this->x->dedupe->maxClusterSize);
        $plan = ReclusterPlan::of($members, $result);
        [$assigned, $retired] = IdMapping::map($plan->parts, $oldOf);

        $newId = [];
        $fresh = array_keys(array_filter($assigned, static fn(?int $id): bool => $id === null));
        $ids = $fresh === [] ? [] : array_map(static fn(array $r): int => Coerce::int($r['id']), $c->fetchAll(sprintf('SELECT nextval(CAST(%s AS regclass)) AS id FROM generate_series(1, %d) ORDER BY 1', LinkageTables::quote($this->x->t('cluster_seq')), count($fresh))));
        foreach ($plan->parts as $i => $part) {
            $newId[$i] = $assigned[$i] ?? array_shift($ids) ?? throw new \LogicException('No cluster id for a new part.');
        }
        $cut = array_flip($plan->cut);
        $clusterOf = [];
        $rowsIds = $rowsCluster = $rowsCut = [];
        foreach ($plan->parts as $i => $part) {
            foreach ($part as $key) {
                $clusterOf[$key] = $newId[$i];
                $rowsIds[] = $key;
                $rowsCluster[] = $newId[$i];
                $rowsCut[] = isset($cut[$key]);
            }
        }
        $leaving = array_values(array_filter($plan->alone, static fn(string $k): bool => isset($oldOf[$k])));
        if ($leaving !== []) {
            $c->execute(sprintf('DELETE FROM %s WHERE tenant = :t AND id %s', $this->x->t('clusters'), $in('g')), $tt + ['g' => PgArray::of($leaving)]);
        }
        if ($rowsIds !== []) {
            $c->execute(
                sprintf(
                    'INSERT INTO %1$s (tenant, id, cluster_id, run_id, guard_cut, fp, fp_version) SELECT :t, %2$s, x.c, :r, x.g, f.fp, %3$d FROM unnest(CAST(:i AS text[]), CAST(:c AS bigint[]), CAST(:g AS boolean[])) AS x(i, c, g) LEFT JOIN LATERAL (%4$s) f ON true ON CONFLICT (tenant, id) DO UPDATE SET cluster_id = EXCLUDED.cluster_id, run_id = EXCLUDED.run_id, guard_cut = EXCLUDED.guard_cut, fp = EXCLUDED.fp',
                    $this->x->t('clusters'),
                    $this->tables->cast('x.i'),
                    Fingerprint::VERSION,
                    $this->x->fingerprintOf($this->tables->cast('x.i'), 'f'),
                ),
                $tt + ['r' => $live, 'i' => PgArray::of($rowsIds), 'c' => PgArray::of($rowsCluster), 'g' => PgArray::of($rowsCut)] + $this->x->fingerprintParams('f'),
            );
        }
        $this->writeIds($c, $plan->parts, $assigned, $newId, $retired, $oldMembers);
        $this->log($c, $members, $oldOf, $clusterOf, $retired, $newId, $assigned, $edges, $levelsOf, $focus, $event, $deleted, $deletedFrom);

        return [$result->rejected, $applied, $suspended, $levelsOf, $members];
    }

    /**
     * The decisions between the rows of the neighbourhood, filtered as the batch run does (orphan skipped, a changed row suspends under on_change: suspend).
     *
     * @return array{array<string, array{string, string, 's'|'d'}>, array<string, array{string, string, 's'|'d'}>}
     */
    private function decisions(Connection $c, string $list): array
    {
        $applied = $suspended = [];
        $in = sprintf('= ANY(CAST(:%%s AS %s[]))', $this->tables->keyType());
        foreach ($c->fetchAll(
            sprintf(
                'SELECT CAST(d.a AS text) AS a, CAST(d.b AS text) AS b, d.decision, fa.fp IS NULL OR fb.fp IS NULL AS orphan, (d.fp_a IS NOT DISTINCT FROM fa.fp AND d.fp_b IS NOT DISTINCT FROM fb.fp) AS unchanged FROM %s d LEFT JOIN LATERAL (%s) fa ON true LEFT JOIN LATERAL (%s) fb ON true WHERE d.tenant = :t AND d.a %s AND d.b %s ORDER BY d.a, d.b',
                $this->x->t('decisions'),
                $this->x->fingerprintOf('d.a', 'fa'),
                $this->x->fingerprintOf('d.b', 'fb'),
                sprintf($in, 'da'),
                sprintf($in, 'db'),
            ),
            ['t' => $this->x->tenantKey, 'da' => $list, 'db' => $list] + $this->x->fingerprintParams('fa') + $this->x->fingerprintParams('fb'),
        ) as $row) {
            $filter = DecisionFilter::of($row['orphan'] === true, $row['unchanged'] === true, $this->x->dedupe->onChange);
            $d = $row['decision'] === 's' ? 's' : 'd';
            $a = Coerce::str($row['a']);
            $b = Coerce::str($row['b']);
            if ($filter === DecisionFilter::Apply) {
                $applied[$a . "\x1f" . $b] = [$a, $b, $d];
            } elseif ($filter === DecisionFilter::Suspend) {
                $suspended[$a . "\x1f" . $b] = [$a, $b, $d];
            }
        }

        return [$applied, $suspended];
    }

    /**
     * __cluster_ids: new ids active, a kept id whose rows changed touched, an old id nobody took merged into the id of its successor part or gone.
     *
     * @param list<list<string>>      $parts
     * @param array<int, int|null>    $assigned
     * @param array<int, int>         $newId
     * @param array<int, int|null>    $retired
     * @param array<int, list<string>> $oldMembers
     */
    private function writeIds(Connection $c, array $parts, array $assigned, array $newId, array $retired, array $oldMembers): void
    {
        $ids = $this->x->t('cluster_ids');
        $tt = ['t' => $this->x->tenantKey];
        $created = array_values(array_filter($newId, static fn(int $id, int $i): bool => $assigned[$i] === null, \ARRAY_FILTER_USE_BOTH));
        if ($created !== []) {
            $c->execute(sprintf("INSERT INTO %s (tenant, cluster_id, status) SELECT :t, x, 'active' FROM unnest(CAST(:i AS bigint[])) AS x ON CONFLICT (tenant, cluster_id) DO UPDATE SET status = 'active', successor = NULL, changed_at = now()", $ids), $tt + ['i' => PgArray::of($created)]);
        }
        $touched = [];
        foreach ($parts as $i => $part) {
            $old = $assigned[$i];
            if ($old !== null) {
                $before = $oldMembers[$old] ?? [];
                sort($before);
                $after = $part;
                sort($after);
                if ($before !== $after) {
                    $touched[] = $old;
                }
            }
        }
        if ($touched !== []) {
            $c->execute(sprintf("UPDATE %s SET status = 'active', successor = NULL, changed_at = now() WHERE tenant = :t AND cluster_id = ANY(CAST(:i AS bigint[]))", $ids), $tt + ['i' => PgArray::of($touched)]);
        }
        if ($retired !== []) {
            $c->execute(
                sprintf("UPDATE %s c SET status = CASE WHEN m.s IS NULL THEN 'gone' ELSE 'merged' END, successor = m.s, changed_at = now() FROM unnest(CAST(:i AS bigint[]), CAST(:s AS bigint[])) AS m(i, s) WHERE c.tenant = :t AND c.cluster_id = m.i", $ids),
                $tt + ['i' => PgArray::of(array_keys($retired)), 's' => PgArray::of(array_map(static fn(?int $part): ?int => $part === null ? null : $newId[$part], array_values($retired)))],
            );
        }
    }

    /**
     * One membership log row for every row of the neighbourhood whose cluster id changed (and for a deleted row): create, join, merge, split, leave or
     * delete, with the deciding edge of the focus row (its best match edge into its new cluster) and the weights version.
     *
     * @param list<string>                              $members
     * @param array<string, int>                        $oldOf
     * @param array<string, int>                        $clusterOf
     * @param array<int, int|null>                      $retired
     * @param array<int, int>                           $newId
     * @param array<int, int|null>                      $assigned
     * @param list<array{string, string, float}>        $edges
     * @param array<string, string>                     $levelsOf
     */
    private function log(Connection $c, array $members, array $oldOf, array $clusterOf, array $retired, array $newId, array $assigned, array $edges, array $levelsOf, ?string $focus, string $event, ?string $deleted, ?int $deletedFrom): void
    {
        $fresh = [];
        foreach ($newId as $i => $id) {
            if ($assigned[$i] === null) {
                $fresh[$id] = true;
            }
        }
        $successor = array_map(static fn(?int $part): ?int => $part === null ? null : ($newId[$part] ?? null), $retired);
        $rows = [];
        foreach ($members as $key) {
            $old = $oldOf[$key] ?? null;
            $new = $clusterOf[$key] ?? null;
            if ($old === $new) {
                continue;
            }
            $action = match (true) {
                $old === null => isset($fresh[$new]) ? 'create' : 'join',
                $new === null => 'leave',
                ($successor[$old] ?? null) === $new => 'merge', // @codeCoverageIgnore
                default => 'split', // @codeCoverageIgnore
            };
            $best = null;
            if ($key === $focus && $new !== null) {
                foreach ($edges as $edge) {
                    $other = $edge[0] === $key ? $edge[1] : ($edge[1] === $key ? $edge[0] : null);
                    if ($other !== null && ($clusterOf[$other] ?? null) === $new && ($best === null || $edge[2] > $best[2])) {
                        $best = [$other, $edge[2], $levelsOf[$edge[0] . "\x1f" . $edge[1]] ?? null];
                    }
                }
            }
            $rows[] = [$key, $new ?? $old, $action, $best[0] ?? null, $best[1] ?? null, $best[2] ?? null];
        }
        if ($deleted !== null) {
            $rows[] = [$deleted, $deletedFrom, 'delete', null, null, null];
        }
        if ($rows === []) {
            return;
        }
        $c->execute(
            sprintf(
                'INSERT INTO %1$s (tenant, id, cluster_id, action, other, probability, weights_version, levels, origin, event) SELECT :t, %2$s, x.c, x.a, %3$s, x.p, CASE WHEN x.o IS NULL THEN NULL ELSE CAST(:w AS int) END, CAST(x.l AS smallint[]), \'i\', :e FROM unnest(CAST(:i AS text[]), CAST(:c AS bigint[]), CAST(:a AS text[]), CAST(:o AS text[]), CAST(:p AS float8[]), CAST(:l AS text[])) AS x(i, c, a, o, p, l)',
                $this->x->t('membership_log'),
                $this->tables->cast('x.i'),
                'CASE WHEN x.o IS NULL THEN NULL ELSE ' . $this->tables->cast('x.o') . ' END',
            ),
            ['t' => $this->x->tenantKey, 'w' => $this->weights->version, 'e' => $event, 'i' => PgArray::of(array_column($rows, 0)), 'c' => PgArray::of(array_column($rows, 1)), 'a' => PgArray::of(array_column($rows, 2)), 'o' => PgArray::of(array_column($rows, 3)), 'p' => PgArray::of(array_column($rows, 4)), 'l' => PgArray::of(array_column($rows, 5))],
        );
    }

    /**
     * The review queue after the event: K's entries are rebuilt (its review-band pairs without a decision that applies, a suspended decision with its
     * previous value) and the guard cuts of the neighbourhood replaced by the ones this merge made.
     *
     * @param list<array{string, string, float, string, string}> $edges
     * @param array{list<array{string, string, float}>, array<string, array{string, string, 's'|'d'}>, array<string, array{string, string, 's'|'d'}>, array<string, string>, list<string>} $outcome
     */
    private function reviewOf(Connection $c, int $live, string $key, array $edges, array $outcome): void
    {
        [$rejected, $applied, $suspended, $levels, $members] = $outcome;
        $review = $this->x->t('review');
        $tt = ['t' => $this->x->tenantKey];
        $in = sprintf('= ANY(CAST(:%%s AS %s[]))', $this->tables->keyType());
        $list = PgArray::of($members);
        $c->execute(sprintf('DELETE FROM %1$s WHERE tenant = :t AND (a = %2$s OR b = %2$s OR (guard_cut AND a %3$s AND b %4$s))', $review, $this->tables->keyExpr('k'), sprintf($in, 'ma'), sprintf($in, 'mb')), $tt + ['k' => $key, 'ma' => $list, 'mb' => $list]);
        $rows = [];
        foreach ($edges as [$a, $b, $p, $verdict, $l]) {
            $id = $a . "\x1f" . $b;
            if ($verdict === 'r' && !isset($applied[$id])) {
                $rows[$id] = [$a, $b, $p, $l, false, $suspended[$id][2] ?? null];
            }
        }
        foreach ($rejected as [$a, $b, $p]) {
            $rows[$a . "\x1f" . $b] = [$a, $b, $p, $levels[$a . "\x1f" . $b] ?? null, true, null];
        }
        $pairs = [];
        foreach ($edges as [$a, $b, $p, , $l]) {
            $pairs[$a . "\x1f" . $b] = [$p, $l];
        }
        foreach ($suspended as $id => [$a, $b, $d]) {
            if ($a === $key || $b === $key) {
                $rows[$id] = [$a, $b, $pairs[$id][0] ?? null, $pairs[$id][1] ?? null, false, $d];
            }
        }
        if ($rows === []) {
            return;
        }
        $rows = array_values($rows);
        $c->execute(
            sprintf(
                'INSERT INTO %1$s (tenant, a, b, run_id, probability, levels, weights_version, guard_cut, previous) SELECT :t, %2$s, %3$s, :r, x.p, CAST(x.l AS smallint[]), CASE WHEN x.p IS NULL THEN NULL ELSE CAST(:w AS int) END, x.g, x.v FROM unnest(CAST(:a AS text[]), CAST(:b AS text[]), CAST(:p AS float8[]), CAST(:l AS text[]), CAST(:g AS boolean[]), CAST(:v AS text[])) AS x(a, b, p, l, g, v) ON CONFLICT (tenant, a, b) DO UPDATE SET run_id = EXCLUDED.run_id, probability = EXCLUDED.probability, levels = EXCLUDED.levels, weights_version = EXCLUDED.weights_version, guard_cut = EXCLUDED.guard_cut, previous = EXCLUDED.previous',
                $review,
                $this->tables->cast('x.a'),
                $this->tables->cast('x.b'),
            ),
            $tt + ['r' => $live, 'w' => $this->weights->version, 'a' => PgArray::of(array_column($rows, 0)), 'b' => PgArray::of(array_column($rows, 1)), 'p' => PgArray::of(array_column($rows, 2)), 'l' => PgArray::of(array_column($rows, 3)), 'g' => PgArray::of(array_column($rows, 4)), 'v' => PgArray::of(array_column($rows, 5))],
        );
    }
}
