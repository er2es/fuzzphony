<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Golden;

use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\Golden;

/**
 * @internal (experimental) The survivorship of ONE field (spec 6.2): a chain of rules evaluated left to right, each narrowing the candidates, the next
 * breaking the ties; an empty value never wins unless every value is empty; the lowest key breaks what is left. It sees one field's values, the
 * members' source kind and recency and the override, nothing else: no other field of the row, so the golden record of a viewer who may not see
 * a field is a function of the visible data only (a `most_complete` is about THIS field's text, never the completeness of the row).
 *
 * @phpstan-type Member array{key: int|string, value: ?string, kind: ?string, recency: ?float, at: ?string, gate?: ?string}
 */
final class Survivorship
{
    /**
     * @param non-empty-list<Member> $members the cluster's members and their values of the field
     * @param list<string>           $chain   the rules, see Golden::RULES
     * @param list<string>           $kinds   the sources in priority order (a multi-source index)
     * @param string|null            $manual  the key of the member an override names
     * @param list<string>|null      $recent  `most_recent` only picks among the members whose `gate` value is one of these (compared trimmed, ignoring case); null = all
     */
    public static function decide(array $members, array $chain, array $kinds, ?string $manual, ?array $recent = null): GoldenField
    {
        // an override is the reviewer's choice: it wins even over an empty value (and only when the chain has `manual`)
        if ($manual !== null && in_array(Golden::MANUAL, $chain, true)) {
            foreach ($members as $m) {
                if ((string) $m['key'] === $manual) {
                    return new GoldenField($m['value'], $m['key'], Golden::MANUAL, count($members));
                }
            }
        }
        $filled = array_values(array_filter($members, self::filled(...)));
        $pool = $filled === [] ? $members : $filled;
        $candidates = count($pool);
        $rule = null;
        foreach ($chain as $name) {
            $narrowed = count($pool) > 1 ? self::narrow($name, $pool, $kinds, $recent) : $pool;
            if (count($narrowed) < count($pool)) {
                $pool = $narrowed;
                $rule = $name;
            }
        }
        if (count($pool) > 1) {
            usort($pool, static fn(array $a, array $b): int => strnatcmp((string) $a['key'], (string) $b['key']));
            // the members left hold the same value: the rule that got here decided it (`agreed` when none had to); else the lowest key did
            $same = count(array_unique(array_map(self::normal(...), $pool))) === 1;
            $rule = $same ? ($rule ?? 'agreed') : 'key';
        }
        $winner = $pool[0];

        return new GoldenField($winner['value'], $winner['key'], $rule ?? 'single', $candidates, $rule === Golden::MOST_RECENT ? $winner['at'] : null);
    }

    /**
     * @param non-empty-list<Member> $pool
     * @param list<string>           $kinds
     * @param list<string>|null      $recent
     *
     * @return non-empty-list<Member>
     */
    private static function narrow(string $rule, array $pool, array $kinds, ?array $recent): array
    {
        return match ($rule) {
            Golden::SOURCE_PRIORITY => self::best($pool, static function (array $m) use ($kinds): int {
                $rank = array_search($m['kind'], $kinds, true);

                return $rank === false ? -count($kinds) : -$rank; // a source that is not listed ranks last
            }),
            Golden::MOST_RECENT => self::mostRecent($pool, $recent),
            Golden::MOST_COMPLETE => self::best(self::best($pool, self::words(...)), self::length(...)),
            Golden::MOST_FREQUENT => self::mode($pool),
            Golden::LONGEST => self::best($pool, self::length(...)),
            default => $pool,
        };
    }

    /**
     * The most recent member; with a filter only among the members it lets through (nobody matches: the rule does not narrow).
     *
     * @param non-empty-list<Member> $pool
     * @param list<string>|null      $recent
     *
     * @return non-empty-list<Member>
     */
    private static function mostRecent(array $pool, ?array $recent): array
    {
        $score = static fn(array $m): float => Coerce::float($m['recency'] ?? -INF);
        if ($recent === null) {
            return self::best($pool, $score);
        }
        $accept = array_map(static fn(string $v): string => mb_strtolower(trim($v)), $recent);
        $match = array_values(array_filter($pool, static fn(array $m): bool => in_array(mb_strtolower(trim($m['gate'] ?? '')), $accept, true)));

        return $match === [] ? $pool : self::best($match, $score);
    }

    /**
     * @param non-empty-list<Member>                    $pool
     * @param \Closure(Member): (int|float)             $score
     *
     * @return non-empty-list<Member> the members with the highest score
     */
    private static function best(array $pool, \Closure $score): array
    {
        $top = max(array_map($score, $pool));

        /** @var non-empty-list<Member> */
        return array_values(array_filter($pool, static fn(array $m): bool => $score($m) === $top));
    }

    /**
     * @param non-empty-list<Member> $pool
     *
     * @return non-empty-list<Member> the members of the most frequent normalised value (all of them on a tie)
     */
    private static function mode(array $pool): array
    {
        $counts = array_count_values(array_map(self::normal(...), $pool));
        $top = max($counts);

        /** @var non-empty-list<Member> */
        return array_values(array_filter($pool, static fn(array $m): bool => $counts[self::normal($m)] === $top));
    }

    /**
     * The value, trimmed with its white space collapsed.
     *
     * @param Member $m
     */
    private static function text(array $m): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $m['value'] ?? ''));
    }

    /** @param Member $m */
    private static function filled(array $m): bool
    {
        return self::text($m) !== '';
    }

    /** @param Member $m */
    private static function length(array $m): int
    {
        return mb_strlen(self::text($m));
    }

    /** @param Member $m */
    private static function words(array $m): int
    {
        $text = self::text($m);

        return $text === '' ? 0 : substr_count($text, ' ') + 1;
    }

    /** @param Member $m */
    private static function normal(array $m): string
    {
        return mb_strtolower(self::text($m));
    }
}
