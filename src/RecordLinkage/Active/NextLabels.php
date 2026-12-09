<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

/**
 * @internal (experimental) Picks the next pairs to label: the most uncertain ones (closest, in log-odds, to the match or the review
 * threshold) that also teach different things (a pair whose level pattern was already picked is pushed back, a row used twice is skipped).
 * Pure and deterministic.
 */
final class NextLabels
{
    public const int POOL = 500;
    public const int MAX_LIMIT = 50;
    private const float CLAMP = 12.0;
    /** Each pair already picked with the same level pattern costs this much closeness (log-odds): a look-alike must be a whole unit nearer. */
    private const float PATTERN_COST = 1.0;

    /** The log-odds of a probability, clamped to +-12 (a certain pair is far from every threshold, not infinitely far). */
    public static function logit(float $p): float
    {
        $p = min(1.0 - 1e-9, max(1e-9, $p));

        return max(-self::CLAMP, min(self::CLAMP, log($p / (1.0 - $p))));
    }

    /** How far a probability is from the nearer threshold, in log-odds. */
    public static function distance(float $p, float $match, float $review): float
    {
        $l = self::logit($p);

        return min(abs($l - self::logit($match)), abs($l - self::logit($review)));
    }

    /**
     * @param list<array{a: string, b: string, p: float, levels: string, version: ?int}> $candidates undecided pairs, any order
     *
     * @return list<array{a: string, b: string, p: float, levels: string, version: ?int, reason: string}>
     */
    public static function select(array $candidates, int $limit, float $match, float $review): array
    {
        $scored = [];
        foreach ($candidates as $c) {
            $scored[] = [$c, self::distance($c['p'], $match, $review)];
        }
        usort($scored, static fn(array $x, array $y): int => [$x[1], $x[0]['a'], $x[0]['b']] <=> [$y[1], $y[0]['a'], $y[0]['b']]);
        $picked = [];
        $patterns = [];
        $rows = [];
        while (count($picked) < $limit && $scored !== []) {
            $best = null;
            $bestScore = INF;
            foreach ($scored as $i => [$c, $d]) {
                if (($rows[$c['a']] ?? 0) >= 2 || ($rows[$c['b']] ?? 0) >= 2) {
                    unset($scored[$i]);
                    continue;
                }
                $score = $d + self::PATTERN_COST * ($patterns[$c['levels']] ?? 0);
                if ($score < $bestScore) {
                    $best = $i;
                    $bestScore = $score;
                }
            }
            if ($best === null) {
                break;
            }
            $c = $scored[$best][0];
            unset($scored[$best]);
            $patterns[$c['levels']] = ($patterns[$c['levels']] ?? 0) + 1;
            $rows[$c['a']] = ($rows[$c['a']] ?? 0) + 1;
            $rows[$c['b']] = ($rows[$c['b']] ?? 0) + 1;
            $picked[] = $c + ['reason' => $c['p'] >= $match ? NextLabel::NEAR_MATCH : ($c['p'] < $review ? NextLabel::NEAR_REVIEW : NextLabel::INSIDE_BAND)];
        }

        return $picked;
    }
}
