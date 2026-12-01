<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Store\PgArray;

/** @internal The C phase of a dedupe run: components over the match edges and applied decisions, the vetoes inside them, ConstrainedMerge per component, the review set, written to the next tables. */
final class ClusterPhase
{
    public function __construct(private readonly RunContext $x) {}

    public function run(): void
    {
        $graph = RunGraph::load($this->x);
        $nodes = $graph->nodes;
        $rank = $graph->rank;
        $pairs = $graph->pairs;
        $applied = $graph->applied;
        $suspended = $graph->suspended;
        $decisionStats = $graph->decisionStats;

        // plain components over the match edges and the applied "same" decisions
        $finder = new ComponentFinder(count($nodes));
        foreach ($graph->linked as [$a, $b, , $v]) {
            if ($v === 'm' && !isset($applied[$a . "\x1f" . $b])) {
                $finder->union($rank[$a], $rank[$b]);
            }
        }
        foreach ($graph->linkedApplied as [$a, $b, $d]) {
            if ($d === 's') {
                $finder->union($rank[$a], $rank[$b]);
            }
        }
        $groups = [];
        foreach ($nodes as $r => $key) {
            $groups[$finder->find($r)][] = $key;
        }
        $edges = $vetoes = $decided = $kept = [];
        foreach ($graph->linked as [$a, $b, $p, $v]) {
            $root = $finder->find($rank[$a]);
            if ($root !== $finder->find($rank[$b])) {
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
                if (isset($rank[$a], $rank[$b]) && ($root = $finder->find($rank[$a])) === $finder->find($rank[$b])) {
                    $p = Coerce::float($row['p']);
                    $vetoes[$root][] = [$a, $b, $p];
                    $kept[] = [$a, $b, $p, 'v', Coerce::str($row['l'])];
                }
            }
            $last = $batch[count($batch) - 1];
            $at = [Coerce::str($last['a']), Coerce::str($last['b'])];
        }
        foreach ($graph->linkedApplied as [$a, $b, $d]) {
            $root = $finder->find($rank[$a]);
            if ($root === $finder->find($rank[$b])) {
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
}
