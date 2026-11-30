<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

/**
 * @internal What a re-clustering of one cluster's members decided, as a pure value: the parts (largest first, ties in key order, so the
 * largest keeps the cluster number), the rows left alone (they leave the clustering) and the rows of a cut edge (guard_cut). The statements
 * that write it differ by table (the run's next tables, the live ones) and stay with the callers.
 */
final readonly class ReclusterPlan
{
    /**
     * @param list<list<string>> $parts
     * @param list<string>       $alone
     * @param list<string>       $cut
     */
    private function __construct(
        public array $parts,
        public array $alone,
        public array $cut,
    ) {}

    /** @param list<string> $members */
    public static function of(array $members, MergeResult $result): self
    {
        $parts = $result->clusters;
        usort($parts, static fn(array $x, array $y): int => count($y) <=> count($x));
        $placed = $parts === [] ? [] : array_merge(...$parts);
        $cut = [];
        foreach ($result->rejected as [$a, $b]) {
            $cut[$a] = $cut[$b] = true;
        }

        return new self($parts, array_values(array_diff($members, $placed)), array_map(strval(...), array_keys($cut)));
    }
}
