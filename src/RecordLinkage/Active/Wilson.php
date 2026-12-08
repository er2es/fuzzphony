<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

/** @internal (experimental) The Wilson score interval of a proportion (95 %), honest with small samples. */
final class Wilson
{
    private const float Z = 1.959964;

    /** @return array{float, float} lower and upper bound of successes / n (0..1 for n = 0) */
    public static function interval(int $successes, int $n): array
    {
        if ($n <= 0) {
            return [0.0, 1.0];
        }
        $p = $successes / $n;
        $z2 = self::Z * self::Z;
        $centre = $p + $z2 / (2 * $n);
        $spread = self::Z * sqrt(($p * (1 - $p) + $z2 / (4 * $n)) / $n);
        $denominator = 1 + $z2 / $n;

        return [max(0.0, ($centre - $spread) / $denominator), min(1.0, ($centre + $spread) / $denominator)];
    }
}
