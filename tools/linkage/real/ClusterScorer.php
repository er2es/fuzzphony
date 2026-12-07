<?php

declare(strict_types=1);

/**
 * Cluster-level scoring against a truth: pairwise precision/recall/F1 from the (predicted, true) contingency counts (sum of C(n,2), no pair
 * materialisation), B-cubed, purity, inverse purity, over-merged clusters. A row outside every cluster is a cluster of its own.
 */
final class ClusterScorer
{
    /**
     * @param array<int, int|string> $cluster row id => predicted cluster (missing = singleton)
     * @param array<int, int>        $truth   row id => true entity
     *
     * @return array<string, int|float>
     */
    public static function score(array $cluster, array $truth): array
    {
        $cells = [];
        $predicted = [];
        $actual = [];
        foreach ($truth as $id => $entity) {
            $c = $cluster[$id] ?? -$id - 1;
            $cells[$c][$entity] = ($cells[$c][$entity] ?? 0) + 1;
            $predicted[$c] = ($predicted[$c] ?? 0) + 1;
            $actual[$entity] = ($actual[$entity] ?? 0) + 1;
        }
        $total = count($truth);
        $correct = 0;
        $purity = 0;
        $b3p = 0.0;
        $b3r = 0.0;
        $over = 0;
        $largest = 0;
        $inverse = [];
        foreach ($cells as $c => $byEntity) {
            $max = 0;
            foreach ($byEntity as $entity => $n) {
                $correct += intdiv($n * ($n - 1), 2);
                $max = max($max, $n);
                $b3p += $n * $n / $predicted[$c];
                $b3r += $n * $n / $actual[$entity];
                $inverse[$entity] = max($inverse[$entity] ?? 0, $n);
            }
            $purity += $max;
            $over += count($byEntity) > 1 ? 1 : 0;
            $largest = max($largest, $predicted[$c]);
        }
        /** @param array<int|string, int> $sizes */
        $pairs = static function (array $sizes): int {
            $sum = 0;
            foreach ($sizes as $n) {
                $sum += intdiv($n * ($n - 1), 2);
            }

            return $sum;
        };
        $p = $correct / max(1, $pairs($predicted));
        $r = $correct / max(1, $pairs($actual));
        $q = $b3p / max(1, $total);
        $s = $b3r / max(1, $total);

        return [
            'rows' => $total, 'predicted_clusters' => count($predicted), 'true_clusters' => count($actual), 'true_pairs' => $pairs($actual), 'predicted_pairs' => $pairs($predicted),
            'pairwise_precision' => round(100 * $p, 2), 'pairwise_recall' => round(100 * $r, 2), 'pairwise_f1' => round(200 * $p * $r / max(1e-9, $p + $r), 2),
            'bcubed_precision' => round(100 * $q, 2), 'bcubed_recall' => round(100 * $s, 2), 'bcubed_f1' => round(200 * $q * $s / max(1e-9, $q + $s), 2),
            'purity' => round(100 * $purity / max(1, $total), 2), 'inverse_purity' => round(100 * array_sum($inverse) / max(1, $total), 2),
            'over_merged_clusters' => $over, 'largest_cluster' => $largest,
        ];
    }

    /**
     * Connected components of the given edges over the rows (union-find), as row id => component.
     *
     * @param list<int>                $ids
     * @param iterable<array{int, int}> $edges
     *
     * @return array<int, int>
     */
    public static function components(array $ids, iterable $edges): array
    {
        $parent = array_combine($ids, $ids);
        $find = static function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }

            return $x;
        };
        foreach ($edges as [$a, $b]) {
            $x = $find($a);
            $y = $find($b);
            if ($x !== $y) {
                $parent[max($x, $y)] = min($x, $y);
            }
        }
        foreach ($ids as $id) {
            $parent[$id] = $find($id);
        }

        return $parent;
    }
}
