<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Training;

/**
 * @internal (experimental) The maths of the training, pure and deterministic (fixed iteration order, no randomness).
 *
 * Comparators are numbered 0..K-1 and their non-missing levels 0..L-1 (best first); a pair is a pattern of level indexes, -1 = missing
 * (no evidence: left out of both the likelihood and the counts). Patterns are counted: "0,-1,3" => 17.
 *
 * fit(): MAP-EM of the match share lambda and of m (P(level | match)) per comparator with u (P(level | non-match)) FIXED, as the spec
 * asks: u comes from random pairs, which are almost all non-matches. A comparator that is not free in a pass (its agreement is forced by
 * the blocking) is not estimated there and not used in the likelihood. The prior m is the start value and the centre of a Dirichlet
 * pseudo-count of PSEUDO_COUNT pairs, so a rare level cannot collapse to 0. Anchors (the identifiers) take part in the likelihood
 * with m HELD at its prior (an identifier of the same person agrees unless mistyped or missing, which the prior knows): siblings and
 * households look alike on names, places and mothers, and with a free identifier m EM can settle on "same family" as the match class
 * (the identifier's m then drops to the share of real matches among families). The held identifier tells them apart; once EM has
 * converged, the anchors' own m is estimated in one M-step from the final posteriors, so it is learned without feeding back.
 */
final class Em
{
    public const float PSEUDO_COUNT = 50.0;
    public const float TOLERANCE = 1e-4;
    public const float START_LAMBDA = 0.1;
    /** The bounds of lambda and of every probability EM divides by. */
    public const float EPSILON = 1e-6;
    /**
     * The floor of a trained m (TrainOptions::$minM by default): a level that never occurred among the sampled matches (the generator's
     * mother names never differed within an entity: m disagree < 0.0005, -11 bits) must not veto a real match over one typo.
     */
    public const float MIN_M = 1e-3;
    /**
     * Expected matched pairs below which a level's m is (almost) only the Dirichlet pseudo-count: such a level is not a reference of the
     * monotonic chain in sanity() (its factor is the prior's guess, not data, and must not cap the levels after it).
     */
    public const float NEGLIGIBLE_EVIDENCE = 5.0;

    /**
     * @param array<int|string, int|float> $patterns pattern => count
     * @param array<int, array<int, float>>        $u        per comparator, u per level (fixed)
     * @param array<int, array<int, float>>        $prior    per comparator, the prior m per level (normalised here)
     * @param array<int, bool>               $free     per comparator: estimated in this pass
     * @param list<int>                $anchors  comparators used in the likelihood with m held at the prior
     *
     * @return array{m: array<int, array<int, float>>, lambda: float, iterations: int, converged: bool, evidence: array<int, float>, counts: array<int, array<int, float>>}
     *                                                                                                       evidence = per comparator, the expected matched pairs with a value (the weight of this pass's m); counts = the same per level
     */
    public static function fit(array $patterns, array $u, array $prior, array $free, array $anchors, int $maxIterations): array
    {
        $rows = self::decode($patterns);
        $prior = array_map(self::normalise(...), $prior);
        $m = $prior;
        $lambda = self::START_LAMBDA;
        $iterations = 0;
        $converged = false;
        while ($iterations < $maxIterations) {
            ++$iterations;
            [$matched, $total, $counts, $evidence] = self::expect($rows, $m, $u, $lambda, $free);
            $next = self::bound($total > 0.0 ? $matched / $total : $lambda);
            $delta = abs($next - $lambda);
            $lambda = $next;
            foreach ($prior as $k => $start) {
                if ($free[$k] && !in_array($k, $anchors, true)) {
                    $value = self::maximise($counts[$k], $evidence[$k], $start);
                    $delta = max($delta, ...array_map(static fn(float $a, float $b): float => abs($a - $b), $value, $m[$k]));
                    $m[$k] = $value;
                }
            }
            if ($delta < self::TOLERANCE) {
                $converged = true;
                break;
            }
        }
        // the anchors' m once, from the final posteriors (computed with their prior m): no feedback into the classes
        [, , $counts, $evidence] = self::expect($rows, $m, $u, $lambda, $free);
        foreach ($anchors as $k) {
            if ($free[$k]) {
                $m[$k] = self::maximise($counts[$k], $evidence[$k], $prior[$k]);
            }
        }

        return ['m' => $m, 'lambda' => $lambda, 'iterations' => $iterations, 'converged' => $converged, 'evidence' => $evidence, 'counts' => $counts];
    }

    /**
     * The E-step: the expected matches among the pairs, and per free comparator and level the expected matched pairs.
     *
     * @param list<array{list<int>, float}>  $rows
     * @param array<int, array<int, float>>  $m
     * @param array<int, array<int, float>>  $u
     * @param array<int, bool>               $free
     *
     * @return array{float, float, array<int, array<int, float>>, array<int, float>}
     */
    private static function expect(array $rows, array $m, array $u, float $lambda, array $free): array
    {
        $matched = 0.0;
        $total = 0.0;
        $counts = array_map(static fn(array $levels): array => array_fill(0, count($levels), 0.0), $m);
        $evidence = array_fill(0, count($m), 0.0);
        foreach ($rows as [$levels, $n]) {
            $p = self::posterior($levels, $m, $u, $lambda, $free);
            $matched += $n * $p;
            $total += $n;
            foreach ($levels as $k => $level) {
                if ($level >= 0 && $free[$k]) {
                    $counts[$k][$level] += $n * $p;
                    $evidence[$k] += $n * $p;
                }
            }
        }

        return [$matched, $total, $counts, $evidence];
    }

    /**
     * The M-step of one comparator (MAP with the Dirichlet prior).
     *
     * @param array<int, float> $counts
     * @param array<int, float> $prior
     *
     * @return array<int, float>
     */
    private static function maximise(array $counts, float $evidence, array $prior): array
    {
        return array_map(static fn(float $c, float $centre): float => ($c + self::PSEUDO_COUNT * $centre) / ($evidence + self::PSEUDO_COUNT), $counts, $prior);
    }

    /**
     * Lambda alone (m and u fixed, every comparator used): the share of true matches among the pairs, e.g. among all blocked candidates.
     *
     * @param array<int|string, int|float> $patterns
     * @param array<int, array<int, float>>        $m
     * @param array<int, array<int, float>>        $u
     *
     * @return array{lambda: float, iterations: int, converged: bool}
     */
    public static function lambda(array $patterns, array $m, array $u, int $maxIterations): array
    {
        $rows = self::decode($patterns);
        $free = array_fill(0, count($m), true);
        $lambda = self::START_LAMBDA;
        $iterations = 0;
        $converged = false;
        while ($iterations < $maxIterations) {
            ++$iterations;
            $matched = 0.0;
            $total = 0.0;
            foreach ($rows as [$levels, $n]) {
                $matched += $n * self::posterior($levels, $m, $u, $lambda, $free);
                $total += $n;
            }
            $next = self::bound($total > 0.0 ? $matched / $total : $lambda);
            $delta = abs($next - $lambda);
            $lambda = $next;
            if ($delta < self::TOLERANCE) {
                $converged = true;
                break;
            }
        }

        return ['lambda' => $lambda, 'iterations' => $iterations, 'converged' => $converged];
    }

    /**
     * u from the level counts of random pairs, with the prior as a Dirichlet pseudo-count (a level never seen keeps a small u).
     *
     * @param array<int, float> $counts
     * @param array<int, float> $prior
     *
     * @return array<int, float>
     */
    public static function smooth(array $counts, array $prior): array
    {
        $prior = self::normalise($prior);
        $total = array_sum($counts);

        return array_map(static fn(float $c, float $p): float => ($c + self::PSEUDO_COUNT * $p) / ($total + self::PSEUDO_COUNT), $counts, $prior);
    }

    /**
     * The sanity check of one comparator: the best level must be more likely among matches than among non-matches (else EM took another
     * class for the matches: the caller keeps the priors), and the Bayes factor m/u must not rise along the declared order. A later,
     * weaker level whose factor exceeds the reference (the factor of the last level with evidence) is capped at it on the side the data
     * says least about: its u is raised when the random pairs are consistent with the raised u (the level was (almost) never seen among
     * them: u was the prior's guess, e.g. an identifier one edit apart), else its m is lowered (u is measured). A level with negligible
     * evidence among the matches (NEGLIGIBLE_EVIDENCE expected matched pairs, $levelEvidence) is capped like any other but never
     * becomes the reference. m and u come back normalised (which scales every factor alike, so the order holds).
     *
     * @param array<int, float> $m
     * @param array<int, float> $u
     * @param array<int, float> $levelEvidence per level, the expected matched pairs behind m (none given = every level has evidence)
     * @param array<int, float> $uCounts       per level, the random pairs that measured u (none given = u is measured on every level)
     *
     * @return array{ok: bool, m: array<int, float>, u: array<int, float>, capped: list<int>}
     */
    public static function sanity(array $m, array $u, array $levelEvidence = [], array $uCounts = []): array
    {
        $u = self::normalise($u);
        if (!($m[0] > $u[0])) {
            return ['ok' => false, 'm' => $m, 'u' => $u, 'capped' => []];
        }
        $pairs = array_sum($uCounts);
        $capped = [];
        $reference = $m[0] / max($u[0], self::EPSILON);
        foreach ($m as $level => $value) {
            if ($level === 0) {
                continue;
            }
            $factor = $value / max($u[$level], self::EPSILON);
            if ($factor > $reference) {
                $raised = $value / $reference;
                if ($uCounts !== [] && $raised * $pairs <= max($uCounts[$level] ?? 0.0, self::NEGLIGIBLE_EVIDENCE)) {
                    $u[$level] = $raised;
                } else {
                    $m[$level] = $reference * max($u[$level], self::EPSILON);
                }
                $capped[] = $level;
                $factor = $reference;
            }
            if (($levelEvidence[$level] ?? self::NEGLIGIBLE_EVIDENCE) >= self::NEGLIGIBLE_EVIDENCE) {
                $reference = $factor;
            }
        }

        return ['ok' => true, 'm' => self::normalise($m), 'u' => self::normalise($u), 'capped' => $capped];
    }

    /**
     * m with every level at least $min: a level below it is raised to it, the others give the mass in proportion (repeated until none
     * is below; a floor above 1/levels gives the uniform distribution).
     *
     * @param array<int, float> $m
     *
     * @return array<int, float>
     */
    public static function floor(array $m, float $min = self::MIN_M): array
    {
        $min = min($min, 1.0 / max(1, count($m)));
        $m = self::normalise($m);
        $held = [];
        while (true) {
            $low = array_filter($m, static fn(float $v, int $l): bool => !isset($held[$l]) && $v < $min, \ARRAY_FILTER_USE_BOTH);
            if ($low === []) {
                return $m;
            }
            foreach (array_keys($low) as $l) {
                $held[$l] = true;
            }
            $free = array_sum(array_diff_key($m, $held));
            $scale = $free > 0.0 ? (1.0 - $min * count($held)) / $free : 0.0;
            foreach ($m as $l => $v) {
                $m[$l] = isset($held[$l]) ? $min : $v * $scale;
            }
        }
    }

    /**
     * @param array<int|string, int|float> $patterns
     *
     * @return list<array{list<int>, float}>
     */
    private static function decode(array $patterns): array
    {
        ksort($patterns, \SORT_STRING); // the same sums in the same order whatever order the pairs came in (last-bit identical)
        $rows = [];
        foreach ($patterns as $pattern => $n) {
            $rows[] = [array_map(intval(...), explode(',', (string) $pattern)), (float) $n];
        }

        return $rows;
    }

    /**
     * @param list<int>         $levels
     * @param array<int, array<int, float>> $m
     * @param array<int, array<int, float>> $u
     * @param array<int, bool>        $free
     */
    private static function posterior(array $levels, array $m, array $u, float $lambda, array $free): float
    {
        $match = $lambda;
        $other = 1.0 - $lambda;
        foreach ($levels as $k => $level) {
            if ($level >= 0 && $free[$k]) {
                $match *= max($m[$k][$level], self::EPSILON);
                $other *= max($u[$k][$level], self::EPSILON);
            }
        }

        return $match / ($match + $other);
    }

    /**
     * @param array<int, float> $values
     *
     * @return array<int, float>
     */
    private static function normalise(array $values): array
    {
        $sum = array_sum($values);

        return array_map(static fn(float $v): float => $v / $sum, $values);
    }

    private static function bound(float $lambda): float
    {
        return min(1.0 - self::EPSILON, max(self::EPSILON, $lambda));
    }
}
