<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

/**
 * @internal (experimental) Constrained merging (spec 13.4), the one cluster-building function of linkage: a pure function of its input,
 * with no global state, callable on any subset of rows (the batch run calls it per connected component; incremental linkage and forget
 * will call it on a neighbourhood).
 *
 * Order: the "same" decisions first, then the match edges by probability descending, ties by the members' order. Two clusters merge only
 * when the result has at most $maxClusterSize rows, no "different" decision joins them (cannot-link: "different" wins over any chain of
 * "same") and no scored pair between them is below the veto probability (the chaining guard: A~B and B~C do not pull C to A when A and C
 * strongly disagree). A decided pair is the human's: its own veto or edge is ignored. A rejected edge is returned (it goes to review with
 * guard_cut); a rejected "same" decision is a conflict (the run counts it, the doctor lists it).
 *
 * Determinism: the result depends only on the input values and the order of $members (give it in key order), never on the order of the
 * edges, vetoes or decisions. O(E log E + E x cluster size) with union by size, no recursion.
 */
final class ConstrainedMerge
{
    /**
     * @param list<string>                              $members   the rows, in key order (the tie-break order)
     * @param list<array{string, string, float}>        $edges     pairs with P >= match: a, b, P
     * @param list<array{string, string, float}>        $vetoes    pairs with P < veto: a, b, P
     * @param list<array{string, string, 's'|'d'}>      $decisions the decisions that apply: a, b, same or different
     */
    public static function run(array $members, array $edges, array $vetoes, array $decisions, int $maxClusterSize): MergeResult
    {
        $rank = array_flip($members);
        $pair = static function (string $a, string $b) use ($rank): ?array {
            if (!isset($rank[$a], $rank[$b]) || $a === $b) {
                return null; // a row outside the subset, or a pair with itself: not this call's business
            }

            return $rank[$a] < $rank[$b] ? [$rank[$a], $rank[$b]] : [$rank[$b], $rank[$a]];
        };
        $decided = [];
        $same = [];
        $cannot = array_fill(0, count($members), []);
        foreach ($decisions as [$a, $b, $decision]) {
            $p = $pair($a, $b);
            if ($p === null) {
                continue;
            }
            $decided[$p[0] . ':' . $p[1]] = $decision;
        }
        ksort($decided, \SORT_STRING);
        foreach ($decided as $id => $decision) {
            [$x, $y] = array_map(intval(...), explode(':', (string) $id));
            if ($decision === 's') {
                $same[] = [$x, $y];
            } else {
                $cannot[$x][$y] = true;
                $cannot[$y][$x] = true;
            }
        }
        usort($same, static fn(array $l, array $r): int => $l <=> $r);
        foreach ($vetoes as [$a, $b]) {
            $p = $pair($a, $b);
            if ($p !== null && !isset($decided[$p[0] . ':' . $p[1]])) {
                $cannot[$p[0]][$p[1]] = true;
                $cannot[$p[1]][$p[0]] = true;
            }
        }
        $sorted = [];
        foreach ($edges as [$a, $b, $probability]) {
            $p = $pair($a, $b);
            $id = $p === null ? '' : $p[0] . ':' . $p[1];
            if ($p !== null && !isset($decided[$id]) && $probability > ($sorted[$id][0] ?? -1.0)) {
                $sorted[$id] = [$probability, $p[0], $p[1]];
            }
        }
        $sorted = array_values($sorted);
        usort($sorted, static fn(array $l, array $r): int => [$r[0], $l[1], $l[2]] <=> [$l[0], $r[1], $r[2]]);

        $parent = range(0, max(0, count($members) - 1));
        $set = array_map(static fn(int $i): array => [$i], array_keys($members));
        $find = static function (int $x) use (&$parent): int {
            $root = $x;
            while ($parent[$root] !== $root) {
                $root = $parent[$root];
            }
            while ($parent[$x] !== $root) {
                [$parent[$x], $x] = [$root, $parent[$x]];
            }

            return $root;
        };
        $merge = static function (int $x, int $y) use (&$parent, &$set, $find, $cannot, $maxClusterSize): bool {
            $rx = $find($x);
            $ry = $find($y);
            if ($rx === $ry) {
                return true;
            }
            if (count($set[$rx]) + count($set[$ry]) > $maxClusterSize) {
                return false;
            }
            [$small, $large] = count($set[$rx]) <= count($set[$ry]) ? [$rx, $ry] : [$ry, $rx];
            foreach ($set[$small] as $member) {
                foreach (array_keys($cannot[$member]) as $other) {
                    if ($find($other) === $large) {
                        return false;
                    }
                }
            }
            $parent[$small] = $large;
            array_push($set[$large], ...$set[$small]);
            $set[$small] = [];

            return true;
        };

        $conflicts = [];
        foreach ($same as [$x, $y]) {
            if (!$merge($x, $y)) {
                $conflicts[] = [$members[$x], $members[$y]];
            }
        }
        $rejected = [];
        foreach ($sorted as [$probability, $x, $y]) {
            if (!$merge($x, $y)) {
                $rejected[] = [$members[$x], $members[$y], $probability];
            }
        }

        $clusters = [];
        foreach ($set as $root => $rows) {
            if (count($rows) >= 2 && $parent[$root] === $root) {
                sort($rows);
                $clusters[$rows[0]] = array_map(static fn(int $i): string => $members[$i], $rows);
            }
        }
        ksort($clusters);

        return new MergeResult(array_values($clusters), $rejected, $conflicts);
    }
}
