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
     * @return array<string, float>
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
            [$a, $c] = explode(',', $pattern);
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
        self::assertEqualsWithDelta(0.2 / 600.0, $checked['u'][1], 1e-12, 'level 1 capped at the factor of level 0');
        self::assertSame([0.1, 0.8989], [$checked['u'][2], $checked['u'][3]]);
        self::assertSame([], Em::sanity([0.9, 0.1], [0.1, 0.9])['capped']);
    }
}
