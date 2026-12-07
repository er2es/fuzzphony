<?php

declare(strict_types=1);

/** The committed aggregate numbers of a published run (no row-level data) and the check of a new run against them. */
final class Baseline
{
    public const array KEYS = ['pairwise_precision', 'pairwise_recall', 'pairwise_f1', 'bcubed_f1', 'purity'];

    public static function key(string $dataset, int $rows, int $seed): string
    {
        return sprintf('%s-%d-%d', $dataset, $rows, $seed);
    }

    /**
     * @param array<string, int|float> $clusters the ClusterScorer result
     *
     * @return array<string, int|float>
     */
    public static function entry(array $clusters): array
    {
        return array_intersect_key($clusters, array_flip(self::KEYS));
    }

    /**
     * The differences (in percentage points) that exceed the tolerance; empty = the run still matches the baseline.
     *
     * @param array<string, int|float> $clusters
     * @param array<string, int|float> $entry
     *
     * @return list<string>
     */
    public static function compare(array $clusters, array $entry, float $tolerance): array
    {
        $problems = [];
        foreach (self::KEYS as $key) {
            if (!isset($entry[$key])) {
                $problems[] = $key . ': missing in the baseline';
            } elseif (abs((float) $clusters[$key] - (float) $entry[$key]) > $tolerance) {
                $problems[] = sprintf('%s: %.2f, baseline %.2f (tolerance %.2f)', $key, $clusters[$key], $entry[$key], $tolerance);
            }
        }

        return $problems;
    }
}
