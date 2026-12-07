<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Training\Em;
use PHPUnit\Framework\TestCase;

/** The training maths on matrices with known parameters: EM recovers m and lambda (u fixed), priors, anchors, sanity. */
final class EmTest extends TestCase
{
    private const array M = [[0.80, 0.15, 0.05], [0.90, 0.10], [0.70, 0.20, 0.10]];
    private const array U = [[0.01, 0.09, 0.90], [0.05, 0.95], [0.02, 0.18, 0.80]];
    private const array PRIOR = [[0.5, 0.3, 0.2], [0.6, 0.4], [0.4, 0.3, 0.3]];

    /**
     * Expected pattern counts of N pairs drawn from the mixture (every comparator missing with probability $missing).
     *
     * @param array<int, array<int, float>> $m
     * @param array<int, array<int, float>> $u
     *
     * @return array<int|string, float>
     */
    private static function patterns(float $lambda, array $m, array $u, float $n = 1e6, float $missing = 0.0): array
    {
        $patterns = ['' => [1.0, 1.0]];
        foreach ($m as $k => $levels) {
            $next = [];
            foreach ($patterns as $prefix => [$pm, $pu]) {
                foreach (array_keys($levels) as $l) {
                    $next[ltrim($prefix . ',' . $l, ',')] = [$pm * (1 - $missing) * $m[$k][$l], $pu * (1 - $missing) * $u[$k][$l]];
                }
                if ($missing > 0.0) {
                    $next[ltrim($prefix . ',-1', ',')] = [$pm * $missing, $pu * $missing];
                }
            }
            $patterns = $next;
        }

        return array_map(static fn(array $p): float => $n * ($lambda * $p[0] + (1 - $lambda) * $p[1]), $patterns);
    }

    public function testRecoversMAndLambdaWithUFixed(): void
    {
        foreach ([0.05, 0.2, 0.5] as $lambda) {
            $fit = Em::fit(self::patterns($lambda, self::M, self::U, 1e6, 0.1), self::U, self::PRIOR, [true, true, true], [], 500);

            self::assertTrue($fit['converged']);
            self::assertEqualsWithDelta($lambda, $fit['lambda'], 0.02);
            foreach (self::M as $k => $levels) {
                foreach ($levels as $l => $m) {
                    self::assertEqualsWithDelta($m, $fit['m'][$k][$l], 0.02, sprintf('lambda %.2f comparator %d level %d', $lambda, $k, $l));
                }
            }
        }
    }

    public function testAComparatorThatIsNotFreeKeepsItsPriorAndIsLeftOutOfTheLikelihood(): void
    {
        // comparator 1 is forced to agree by the blocking: every pair has level 0 there, which says nothing about matches
        $patterns = [];
        foreach (self::patterns(0.3, [self::M[0], self::M[2]], [self::U[0], self::U[2]]) as $pattern => $n) {
            [$a, $c] = explode(',', (string) $pattern);
            $patterns[$a . ',0,' . $c] = $n;
        }
        $fit = Em::fit($patterns, self::U, self::PRIOR, [true, false, true], [], 500);

        self::assertEqualsWithDelta(0.3, $fit['lambda'], 0.02);
        self::assertSame([0.6, 0.4], $fit['m'][1]);
        self::assertSame(0.0, $fit['evidence'][1]);
        self::assertEqualsWithDelta(0.8, $fit['m'][0][0], 0.02);
    }

    public function testTheDirichletPriorKeepsARareLevelAwayFromZero(): void
    {
        $fit = Em::fit(['0' => 10.0, '2' => 10.0], [[0.01, 0.09, 0.90]], [[0.5, 0.3, 0.2]], [true], [], 200);

        self::assertGreaterThan(0.1, $fit['m'][0][1], 'never seen, still 50 pseudo-pairs of prior');
        self::assertEqualsWithDelta(1.0, array_sum($fit['m'][0]), 1e-9);
    }

    public function testAnAnchoredIdentifierKeepsHouseholdsOutOfTheMatchClass(): void
    {
        // 100 true matches (name and tax id agree), 900 household pairs (same name, other tax id), 9000 others: truth lambda = 0.01.
        // u of the name comes from random pairs (rare agreement), so a free EM takes "same family" for the match class.
        $patterns = ['0,0' => 100.0, '0,1' => 900.0, '1,1' => 9000.0];
        $u = [[0.01, 0.99], [0.0001, 0.9999]];
        $prior = [[0.9, 0.1], [0.9, 0.1]];

        $loose = Em::fit($patterns, $u, $prior, [true, true], [], 500);
        $anchored = Em::fit($patterns, $u, $prior, [true, true], [1], 500);

        self::assertGreaterThan(0.09, $loose['lambda'], 'the trap: households counted as matches');
        self::assertLessThan(0.2, $loose['m'][1][0], 'and the identifier looks useless');
        self::assertLessThan(0.04, $anchored['lambda']);
        // held during EM, then one M-step from the final posteriors: learned, and above what the trap makes of it
        self::assertGreaterThan($loose['m'][1][0] + 0.2, $anchored['m'][1][0]);
        self::assertEqualsWithDelta(1.0, array_sum($anchored['m'][1]), 1e-9);
        self::assertGreaterThan(0.0, $anchored['evidence'][1]);
        self::assertSame([0.9, 0.1], Em::fit($patterns, $u, $prior, [true, false], [1], 500)['m'][1], 'an anchor that is not free keeps its prior');
    }

    public function testNotConvergedWithinTheIterations(): void
    {
        $fit = Em::fit(self::patterns(0.2, self::M, self::U), self::U, self::PRIOR, [true, true, true], [], 2);

        self::assertFalse($fit['converged']);
        self::assertSame(2, $fit['iterations']);
        self::assertSame(['lambda' => 0.1, 'iterations' => 0, 'converged' => false], Em::lambda([], self::M, self::U, 0));
    }

    public function testLambdaAloneWithMAndUFixed(): void
    {
        $fit = Em::lambda(self::patterns(0.15, self::M, self::U), self::M, self::U, 500);

        self::assertTrue($fit['converged']);
        self::assertEqualsWithDelta(0.15, $fit['lambda'], 0.005);
        self::assertSame(Em::EPSILON, Em::lambda(['2,1,2' => 10.0], [[1e-9, 0.0, 1e-9], [1e-9, 1e-9], [1e-9, 0.0, 1e-9]], self::U, 500)['lambda'], 'bounded away from 0');
        self::assertSame(0.1, Em::fit([], self::U, self::PRIOR, [true, true, true], [], 5)['lambda'], 'no pairs: the start value');
    }

    public function testUFromRandomPairCountsIsSmoothedByThePrior(): void
    {
        $u = Em::smooth([0.0, 50.0, 950.0], [2.0, 3.0, 5.0]);

        self::assertEqualsWithDelta(10.0 / 1050.0, $u[0], 1e-12);
        self::assertEqualsWithDelta(65.0 / 1050.0, $u[1], 1e-12);
        self::assertEqualsWithDelta(1.0, array_sum($u), 1e-12);
    }

    public function testSanityRejectsABestLevelThatFavoursNonMatchesAndCapsRisingFactors(): void
    {
        self::assertFalse(Em::sanity([0.1, 0.9], [0.2, 0.8])['ok']);

        $checked = Em::sanity([0.6, 0.2, 0.15, 0.05], [0.001, 0.0001, 0.1, 0.8989]);
        self::assertTrue($checked['ok']);
        self::assertSame([1], $checked['capped']);
        self::assertSame([0.001, 0.0001, 0.1, 0.8989], $checked['u'], 'u is measured, never raised');
        self::assertEqualsWithDelta(1.0, array_sum($checked['m']), 1e-12);
        self::assertEqualsWithDelta($checked['m'][0] / 0.001, $checked['m'][1] / 0.0001, 1e-6, 'level 1 capped at the factor of level 0 by lowering its m');
        self::assertEqualsWithDelta(0.15 / 0.86, $checked['m'][2], 1e-12, 'then renormalised: 0.6 + 0.06 + 0.15 + 0.05 = 0.86');
        self::assertSame([], Em::sanity([0.9, 0.1], [0.1, 0.9])['capped']);
    }

    public function testSanityKeepsTheFactorsInOrderAndBothDistributionsNormalised(): void
    {
        // the reviewer's case: level 2 (factor 3.25) above level 1 (0.5); raising u to 3.25 would have needed u > 1
        $checked = Em::sanity([0.3, 0.05, 0.65], [0.01, 0.1, 0.2]);

        self::assertTrue($checked['ok']);
        self::assertSame([2], $checked['capped']);
        self::assertEqualsWithDelta(1.0, array_sum($checked['m']), 1e-12);
        self::assertEqualsWithDelta(1.0, array_sum($checked['u']), 1e-12);
        self::assertEqualsWithDelta(0.3 / 0.45, $checked['m'][0], 1e-12);
        self::assertEqualsWithDelta(0.1 / 0.45, $checked['m'][2], 1e-12, 'm lowered to 0.5 x 0.2, then renormalised');
        $factors = array_map(static fn(float $m, float $u): float => $m / $u, $checked['m'], $checked['u']);
        self::assertGreaterThanOrEqual($factors[1], $factors[0]);
        self::assertEqualsWithDelta($factors[1], $factors[2], 1e-9);

        $u = Em::sanity([0.6, 0.4], [1.0, 3.0])['u'];
        self::assertEqualsWithDelta([0.25, 0.75], $u, 1e-12, 'u renormalised');
    }

    public function testALevelWithNegligibleEvidenceDoesNotCapTheLevelsAfterIt(): void
    {
        // level 1 has only pseudo-count evidence and a low factor (2); level 2 has data and factor 4: it stays as measured
        $m = [0.8, 0.02, 0.08, 0.1];
        $u = [0.001, 0.01, 0.02, 0.969];
        $chain = Em::sanity($m, $u, [800.0, 0.4, 80.0, 100.0]);
        self::assertSame([], $chain['capped']);
        self::assertEqualsWithDelta(0.08, $chain['m'][2], 1e-12);

        $all = Em::sanity($m, $u);
        self::assertSame([2], $all['capped'], 'without the evidence every level is a reference');

        // a negligible level is still capped itself when it rises above the reference
        self::assertSame([1], Em::sanity([0.5, 0.4, 0.1], [0.01, 0.001, 0.989], [500.0, 1.0, 100.0])['capped']);
        self::assertSame([], Em::sanity([0.5, 0.4, 0.1], [0.01, 0.1, 0.89], [500.0, Em::NEGLIGIBLE_EVIDENCE, 100.0])['capped'], 'at the bound it counts');
    }

    public function testALevelTheRandomPairsNeverSawHasItsURaisedNotItsMLowered(): void
    {
        // an identifier: exact factor 0.9 / 1e-4 = 9000; one edit 0.09 / 1e-6 = 90000, but no random pair of 100 000 was one edit apart,
        // so u = 1e-6 is the prior's guess: raising it to 0.09 / 9000 = 1e-5 (one expected pair) fits the data, the measured m stays
        $m = [0.9, 0.09, 0.01];
        $u = [0.0001, 0.000001, 0.999899];
        $checked = Em::sanity($m, $u, [900.0, 90.0, 10.0], [10.0, 0.0, 99990.0]);
        self::assertSame([1], $checked['capped']);
        self::assertEqualsWithDelta(0.09, $checked['m'][1], 1e-12, 'm as measured');
        self::assertEqualsWithDelta(1.0, array_sum($checked['u']), 1e-12);
        self::assertEqualsWithDelta($checked['m'][0] / $checked['u'][0], $checked['m'][1] / $checked['u'][1], 1e-3);

        // a million random pairs: u = 1e-5 would mean ten at that level, one was seen: u is measured, m is lowered instead
        $measured = Em::sanity($m, $u, [900.0, 90.0, 10.0], [100.0, 1.0, 999899.0]);
        self::assertLessThan(0.09, $measured['m'][1]);
        $wouldNeedMore = Em::sanity([0.5, 0.45, 0.05], [0.01, 0.0001, 0.9899], [], [1000.0, 0.0, 98990.0]);
        self::assertLessThan(0.45, $wouldNeedMore['m'][1], 'u 0.009 would mean 900 random pairs at that level, none was seen: m is lowered');
    }

    public function testTheFloorKeepsEveryLevelAboveMinMAndTheSumAtOne(): void
    {
        $m = Em::floor([0.9, 0.0995, 0.0005]);
        self::assertSame(Em::MIN_M, $m[2]);
        self::assertEqualsWithDelta(1.0, array_sum($m), 1e-12);
        self::assertEqualsWithDelta(0.9 * 0.999 / 0.9995, $m[0], 1e-12, 'the others give the mass in proportion');

        self::assertSame([0.5, 0.5], Em::floor([0.5, 0.5], 0.01), 'nothing below: unchanged');
        self::assertEqualsWithDelta([0.98, 0.01, 0.01], Em::floor([0.995, 0.0049, 0.0001], 0.01), 1e-12, 'two levels raised');
        self::assertEqualsWithDelta([0.5, 0.5], Em::floor([1.0, 0.0], 0.9), 1e-12, 'a floor above 1/levels: uniform');
        // raising one level pushes another under the floor in a second round
        $chained = Em::floor([0.9895, 0.0104, 0.0001], 0.0104);
        self::assertGreaterThanOrEqual(0.0104 - 1e-12, min([1.0, ...$chained]));
        self::assertEqualsWithDelta(1.0, array_sum($chained), 1e-12);
    }

    public function testTheFitDoesNotDependOnThePatternOrder(): void
    {
        $patterns = self::patterns(0.2, self::M, self::U, 1e4, 0.1);
        $forward = Em::fit($patterns, self::U, self::PRIOR, [true, true, true], [1], 100);
        $backward = Em::fit(array_reverse($patterns, true), self::U, self::PRIOR, [true, true, true], [1], 100);

        self::assertSame(serialize($forward), serialize($backward));
        self::assertSame(serialize(Em::lambda($patterns, self::M, self::U, 100)), serialize(Em::lambda(array_reverse($patterns, true), self::M, self::U, 100)));
        self::assertEqualsWithDelta(array_sum($forward['evidence']), array_sum(array_map(array_sum(...), $forward['counts'])), 1e-6, 'counts are the evidence per level');
    }
}
