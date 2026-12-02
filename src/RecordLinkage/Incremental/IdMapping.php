<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Incremental;

/**
 * @internal (experimental) Which stable cluster id each new part of a re-clustered neighbourhood takes (incremental spec 3.1, 4.1): the same rule
 * as the batch carry-over (ClusterIdCarryOver) on a smaller input. Each part takes the old id it shares the most rows with, each old id at most
 * once; ties: the older (lower) id, then the part that comes first (largest first, then key order). A merge so keeps the larger cluster's id, a
 * split the larger part's. An old id nobody takes is `merged` into the part holding most of its rows, else `gone`.
 *
 * A pure function of its input (no database), so the outcome of an event is reproducible.
 */
final class IdMapping
{
    /**
     * @param list<list<string>>  $parts the new clusters
     * @param array<string, int>  $oldOf row key => the old cluster id it had (a row without one is absent)
     *
     * @return array{array<int, int|null>, array<int, int|null>} per part index its old id (null: a new id is needed), per retired old id the part index of its successor (null: gone)
     */
    public static function map(array $parts, array $oldOf): array
    {
        $shared = [];
        foreach ($parts as $i => $part) {
            foreach ($part as $key) {
                if (isset($oldOf[$key])) {
                    $shared[$i][$oldOf[$key]] = ($shared[$i][$oldOf[$key]] ?? 0) + 1;
                }
            }
        }
        $candidates = [];
        foreach ($shared as $i => $byOld) {
            foreach ($byOld as $old => $n) {
                $candidates[] = [$n, $old, $i];
            }
        }
        usort($candidates, static fn(array $x, array $y): int => [$y[0], $x[1], $x[2]] <=> [$x[0], $y[1], $y[2]]);
        $assigned = array_fill(0, count($parts), null);
        $taken = [];
        foreach ($candidates as [, $old, $i]) {
            if ($assigned[$i] === null && !isset($taken[$old])) {
                $assigned[$i] = $old;
                $taken[$old] = true;
            }
        }
        $retired = [];
        foreach (array_unique(array_values($oldOf)) as $old) {
            if (!isset($taken[$old])) {
                $retired[$old] = null;
            }
        }
        foreach ($candidates as [, $old, $i]) {
            if (array_key_exists($old, $retired) && $retired[$old] === null) {
                $retired[$old] = $i;
            }
        }

        return [$assigned, $retired];
    }
}
