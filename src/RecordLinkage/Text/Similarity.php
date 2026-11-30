<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Text;

/** @internal String similarity for the comparators: Jaro-Winkler, one-edit test (Damerau, one transposition), Jaccard. */
final class Similarity
{
    /** Jaro-Winkler, prefix scale 0.1 over at most 4 characters, boost only above Jaro 0.7. Both empty = 1.0, one empty = 0.0. */
    public static function jaroWinkler(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }
        // an ASCII string is read by its byte offsets (one character each): the same characters mb_str_split() gives, without the arrays
        [$x, $y] = self::ascii($a) && self::ascii($b) ? [$a, $b] : [mb_str_split($a), mb_str_split($b)];
        $lx = is_string($x) ? strlen($x) : count($x);
        $ly = is_string($y) ? strlen($y) : count($y);
        $jaro = self::jaroOf($x, $y, $lx, $ly);
        if ($jaro <= 0.7) {
            return $jaro;
        }
        $prefix = 0;
        for ($max = min(4, $lx, $ly); $prefix < $max && $x[$prefix] === $y[$prefix]; ++$prefix) {
        }

        return $jaro + $prefix * 0.1 * (1.0 - $jaro);
    }

    public static function jaro(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }
        if (self::ascii($a) && self::ascii($b)) {
            return self::jaroOf($a, $b, strlen($a), strlen($b));
        }
        $x = mb_str_split($a);
        $y = mb_str_split($b);

        return self::jaroOf($x, $y, count($x), count($y));
    }

    private static function ascii(string $text): bool
    {
        return preg_match('/[\x80-\xFF]/', $text) !== 1;
    }

    /**
     * The characters of a string, as mb_str_split() gives them (by byte for an ASCII one, which is the same and cheaper).
     *
     * @return list<string>
     */
    private static function chars(string $text): array
    {
        return self::ascii($text) ? str_split($text) : mb_str_split($text);
    }

    /**
     * Jaro over two strings of single-byte characters or two lists of characters (each `$x[$i]` one character either way).
     *
     * @param string|list<string> $x
     * @param string|list<string> $y
     */
    private static function jaroOf(string|array $x, string|array $y, int $lx, int $ly): float
    {
        if ($lx === 0 || $ly === 0) {
            return 0.0;
        }
        $window = max(0, intdiv(max($lx, $ly), 2) - 1);
        $usedY = array_fill(0, $ly, false);
        $matchedX = [];
        for ($i = 0; $i < $lx; ++$i) {
            $from = max(0, $i - $window);
            $to = min($ly - 1, $i + $window);
            $char = $x[$i];
            if (is_string($y)) {
                if ($from > $to) {
                    continue; // past the end of the shorter string: an empty window
                }
                // the first unused equal character in the window, found by strpos() instead of a loop over every position
                for ($j = strpos($y, $char, $from); $j !== false && $j <= $to; $j = strpos($y, $char, $j + 1)) {
                    if (!$usedY[$j]) {
                        $usedY[$j] = true;
                        $matchedX[] = $char;
                        break;
                    }
                }
                continue;
            }
            for ($j = $from; $j <= $to; ++$j) {
                if (!$usedY[$j] && $char === $y[$j]) {
                    $usedY[$j] = true;
                    $matchedX[] = $char;
                    break;
                }
            }
        }
        $matches = count($matchedX);
        if ($matches === 0) {
            return 0.0;
        }
        $half = 0;
        $k = 0;
        for ($j = 0; $j < $ly; ++$j) {
            if ($usedY[$j]) {
                if ($matchedX[$k++] !== $y[$j]) {
                    ++$half;
                }
            }
        }

        return ($matches / $lx + $matches / $ly + ($matches - intdiv($half, 2)) / $matches) / 3.0;
    }

    /** True when the strings are equal or differ by one insertion, deletion, substitution or adjacent transposition. */
    public static function withinOneEdit(string $a, string $b): bool
    {
        $x = self::chars($a);
        $y = self::chars($b);
        $lx = count($x);
        $ly = count($y);
        if (abs($lx - $ly) > 1) {
            return false;
        }
        $i = 0;
        $min = min($lx, $ly);
        while ($i < $min && $x[$i] === $y[$i]) {
            ++$i;
        }
        if ($i === $min) {
            return true; // equal, or one extra trailing character
        }
        if ($lx === $ly) {
            if (array_slice($x, $i + 1) === array_slice($y, $i + 1)) {
                return true; // substitution
            }

            return isset($x[$i + 1]) && $x[$i] === $y[$i + 1] && $x[$i + 1] === $y[$i] && array_slice($x, $i + 2) === array_slice($y, $i + 2);
        }

        return $lx > $ly ? array_slice($x, $i + 1) === array_slice($y, $i) : array_slice($y, $i + 1) === array_slice($x, $i);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    public static function jaccard(array $a, array $b): float
    {
        $a = array_unique($a);
        $b = array_unique($b);
        $union = count(array_unique([...$a, ...$b]));

        return $union === 0 ? 1.0 : count(array_intersect($a, $b)) / $union;
    }
}
