<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Parse\PersonName;
use Fuzzphony\RecordLinkage\Parse\PersonNameParser;
use Fuzzphony\RecordLinkage\Text\Similarity;

/** @internal Person names. The written order is never a disagreement: both reading orders of both sides are tried and the best level wins. */
final class PersonNameComparator implements Comparator, TermFrequency
{
    public const array LEVELS = ['exact', 'same_tokens', 'nickname', 'via_birth_name', 'family_given_close', 'close', 'family_only', 'similar', 'disagree', Comparison::MISSING];

    private const array PRIORS = [
        'exact' => [0.62, 0.0004], 'same_tokens' => [0.05, 0.00005], 'nickname' => [0.04, 0.0002], 'via_birth_name' => [0.045, 0.0003],
        'family_given_close' => [0.08, 0.002], 'close' => [0.04, 0.004], 'family_only' => [0.05, 0.02], 'similar' => [0.02, 0.05], 'disagree' => [0.055, 0.92305],
    ];

    private readonly PersonNameParser $parser;

    public function __construct(private readonly LocalePack $pack)
    {
        $this->parser = new PersonNameParser($pack);
    }

    public function levels(): array
    {
        return self::LEVELS;
    }

    public function priors(): array
    {
        return self::PRIORS;
    }

    /** The whole name (as its nickname-canonical bag) and each family name. */
    public function terms(string $value): array
    {
        $name = $this->variants($value)[0] ?? null;
        if ($name === null) {
            return [];
        }

        return array_values(array_unique(['n:' . $this->bagText($name->tokens), ...array_map(static fn(string $f): string => 'f:' . $f, $name->family)]));
    }

    public function compare(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt = null): Comparison
    {
        $a = $this->variants($probe);
        $b = $this->variants($candidate);
        $c = $this->variants($alt);
        if ($a === [] || ($b === [] && $c === [])) {
            return Comparison::missing();
        }
        $best = $b === [] ? null : $this->main($a, $b);
        if ($this->via($a[0], [$b[0] ?? null, $c[0] ?? null]) && ($best === null || array_search($best->level, self::LEVELS, true) > array_search('via_birth_name', self::LEVELS, true))) {
            return new Comparison('via_birth_name', $best->similarity ?? null, 'married_name');
        }

        return $best ?? Comparison::missing();
    }

    /** @return list<PersonName> */
    private function variants(string|\DateTimeInterface|null $value): array
    {
        if (!is_string($value)) {
            return [];
        }
        $variants = $this->parser->variants($value);

        return $variants[0]->isEmpty() ? [] : $variants;
    }

    /**
     * @param list<PersonName> $a
     * @param list<PersonName> $b
     */
    private function main(array $a, array $b): Comparison
    {
        $similarity = Similarity::jaroWinkler($this->bagText($a[0]->tokens), $this->bagText($b[0]->tokens));
        $best = 9;
        $pair = [$a[0], $b[0]];
        foreach ($a as $x) {
            foreach ($b as $y) {
                $level = $this->level($x, $y, $similarity);
                if ($level < $best) {
                    [$best, $pair] = [$level, [$x, $y]];
                }
            }
        }
        $level = self::LEVELS[$best];

        return new Comparison($level, $best === 0 ? 1.0 : $similarity, match ($level) {
            'same_tokens' => 'other_order',
            'nickname' => 'nickname',
            default => null,
        }, $this->term($best, $pair[0], $pair[1]));
    }

    /** The agreed value of a level whose strength depends on its frequency: the whole name (levels 0-2) or the shared family name (4, 6). */
    private function term(int $level, PersonName $x, PersonName $y): ?string
    {
        if ($level <= 2) {
            return 'n:' . $this->bagText($y->tokens);
        }
        if ($level !== 4 && $level !== 6) {
            return null;
        }
        $shared = array_values(array_intersect($x->family, $y->family));
        sort($shared);

        return 'f:' . $shared[0];
    }

    private function level(PersonName $x, PersonName $y, float $similarity): int
    {
        if ($x->tokens === $y->tokens) {
            return 0;
        }
        $bagX = $this->bag($x->tokens);
        $bagY = $this->bag($y->tokens);
        if ($this->sorted($x->tokens) === $this->sorted($y->tokens)) {
            return 1;
        }
        if ($bagX === $bagY) {
            return 2;
        }
        $familyExact = array_intersect($x->family, $y->family) !== [];
        $familySimilarity = $this->best($x->family, $y->family);
        $givenSimilarity = $this->best($this->canon($x->given), $this->canon($y->given));
        if ($familyExact && $givenSimilarity >= 0.92) {
            return 4;
        }
        if ($familySimilarity >= 0.92 && $givenSimilarity >= 0.92) {
            return 5;
        }
        if ($familyExact) {
            return 6;
        }

        return $similarity >= 0.80 ? 7 : 8;
    }

    /** @param list<PersonName|null> $others */
    private function via(PersonName $a, array $others): bool
    {
        $bagA = $this->bag($a->tokens);
        foreach ($others as $other) {
            if ($other === null) {
                continue;
            }
            if (($a->birth !== [] && $this->bag($a->birth) === $this->bag($other->tokens)) || ($other->birth !== [] && $this->bag($other->birth) === $bagA)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private function canon(array $tokens): array
    {
        return array_map(fn(string $t): string => $this->pack->nicknames[$t] ?? $t, $tokens);
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private function sorted(array $tokens): array
    {
        sort($tokens);

        return $tokens;
    }

    /**
     * @param list<string> $tokens
     * @return list<string> sorted, nickname-canonical, unique
     */
    private function bag(array $tokens): array
    {
        return $this->sorted(array_values(array_unique($this->canon($tokens))));
    }

    /** @param list<string> $tokens */
    private function bagText(array $tokens): string
    {
        return implode(' ', $this->bag($tokens));
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private function best(array $a, array $b): float
    {
        $best = 0.0;
        foreach ($a as $x) {
            foreach ($b as $y) {
                $best = max($best, Similarity::jaroWinkler($x, $y));
            }
        }

        return $best;
    }
}
