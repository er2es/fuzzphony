<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/linkage/real/ClusterScorer.php';
require_once __DIR__ . '/../../../tools/linkage/real/Baseline.php';

/** The cluster scorer and the baseline check of tools/linkage/real (a hand-made fixture, no download, no database). */
final class RealBenchScorerTest extends TestCase
{
    public function testAPerfectClusteringScoresHundred(): void
    {
        $truth = [1 => 10, 2 => 10, 3 => 11, 4 => 11, 5 => 12];
        $m = \ClusterScorer::score([1 => 1, 2 => 1, 3 => 3, 4 => 3], $truth); // row 5 is outside every cluster: a singleton

        self::assertSame(100.0, $m['pairwise_f1']);
        self::assertSame(100.0, $m['purity']);
        self::assertSame(0, $m['over_merged_clusters']);
        self::assertSame(2, $m['true_pairs']);
    }

    public function testAMergeAndASplitLowerPrecisionAndRecall(): void
    {
        // truth: {1,2,3} one entity, {4,5} another; predicted: {1,2} and {3,4,5}
        $truth = [1 => 1, 2 => 1, 3 => 1, 4 => 2, 5 => 2];
        $m = \ClusterScorer::score([1 => 7, 2 => 7, 3 => 8, 4 => 8, 5 => 8], $truth);

        self::assertSame(4, $m['true_pairs']); // 3 + 1
        self::assertSame(4, $m['predicted_pairs']); // 1 + 3
        self::assertSame(50.0, $m['pairwise_precision']); // correct: (1,2) and (4,5)
        self::assertSame(50.0, $m['pairwise_recall']);
        self::assertSame(1, $m['over_merged_clusters']);
        self::assertSame(3, $m['largest_cluster']);
    }

    public function testComponentsJoinTheEdgesTransitively(): void
    {
        $c = \ClusterScorer::components([1, 2, 3, 4], [[1, 2], [2, 3]]);

        self::assertSame($c[1], $c[3]);
        self::assertNotSame($c[1], $c[4]);
    }

    public function testBaselineComparesWithinTheTolerance(): void
    {
        $run = ['pairwise_precision' => 81.4, 'pairwise_recall' => 85.3, 'pairwise_f1' => 83.3, 'bcubed_f1' => 95.1, 'purity' => 95.3, 'rows' => 5];
        $entry = \Baseline::entry($run);

        self::assertSame([], \Baseline::compare($run, $entry, 0.5));
        self::assertSame(['pairwise_f1: 80.00, baseline 83.30 (tolerance 0.50)'], \Baseline::compare([...$run, 'pairwise_f1' => 80.0], $entry, 0.5));
        self::assertSame('nc-100-42', \Baseline::key('nc', 100, 42));
    }
}
