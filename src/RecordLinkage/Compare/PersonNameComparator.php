<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Parse\PersonName;
use Fuzzphony\RecordLinkage\Parse\PersonNameParser;
use Fuzzphony\RecordLinkage\Text\Similarity;

/**
 * @internal Person names. The written order is never a disagreement: both reading orders of both sides are tried and the best level wins.
 * Every step is a pure function of the values, so a value is parsed once (Prepared), a token pair's similarity computed once and a
 * (probe, candidate, alt) triple compared once per memo (bounded): the probe of a lookup, a frequent candidate name, a training sample.
 */
final class PersonNameComparator implements Comparator, TermFrequency
{
    use RemembersComparisons;

    public const array LEVELS = ['exact', 'same_tokens', 'nickname', 'via_birth_name', 'family_given_close', 'close', 'family_only', 'similar', 'disagree', Comparison::MISSING];

    private const array PRIORS = [
        'exact' => [0.62, 0.0004], 'same_tokens' => [0.05, 0.00005], 'nickname' => [0.04, 0.0002], 'via_birth_name' => [0.045, 0.0003],
        'family_given_close' => [0.08, 0.002], 'close' => [0.04, 0.004], 'family_only' => [0.05, 0.02], 'similar' => [0.02, 0.05], 'disagree' => [0.055, 0.92305],
    ];

    private readonly PersonNameParser $parser;
    /** @var array<string, list<Prepared>> a value => its reading orders with what the levels read */
    private array $prepared = [];
    /** @var array<string, float> "a\0b" => Jaro-Winkler of the two texts */
    private array $similar = [];

    public function __construct(private readonly LocalePack $pack)
    {
        $this->parser = new PersonNameParser($pack);
    }

    #[\Override]
    public function levels(): array
    {
        return self::LEVELS;
    }

    #[\Override]
    public function priors(): array
    {
        return self::PRIORS;
    }

    /** The whole name (as its nickname-canonical bag) and each family name. */
    #[\Override]
    public function terms(string $value): array
    {
        $name = $this->variants($value)[0] ?? null;
        if ($name === null) {
            return [];
        }

        return array_values(array_unique(['n:' . $name->bagText, ...array_map(static fn(string $f): string => 'f:' . $f, $name->name->family)]));
    }

    /**
     * The probe's name AND its birth name (the probe's value of the alsoAgainst field) against the candidate's name and birth name: ONE
     * comparison, the better of the name's and the birth name's. The birth name agreeing counts as `via_birth_name` at most (note
     * `birth_name`): the evidence of a shared birth name, never an exact current name, and never added to the name's own level.
     */
    public function compareWithBirthName(?string $probe, string $probeBirth, ?string $candidate, ?string $alt): Comparison
    {
        $byName = $this->compare($probe, $candidate, $alt);
        $byBirth = $this->compare($probeBirth, $candidate, $alt);
        $via = array_search('via_birth_name', self::LEVELS, true);
        if (array_search($byBirth->level, self::LEVELS, true) <= $via && !$byBirth->isMissing()) {
            $byBirth = new Comparison('via_birth_name', $byBirth->similarity, 'birth_name');
        }

        return array_search($byBirth->level, self::LEVELS, true) < array_search($byName->level, self::LEVELS, true) ? $byBirth : $byName;
    }

    #[\Override]
    private function compute(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt): Comparison
    {
        $a = $this->variants($probe);
        $b = $this->variants($candidate);
        $c = $this->variants($alt);
        if ($a === [] || ($b === [] && $c === [])) {
            return Comparison::missing();
        }
        $best = $b === [] ? null : $this->main($a, $b);
        // the candidate's birth name (alt) equal to the probe's name, or a married form that carries the other's name
        if ((($c !== [] && $a[0]->bag === $c[0]->bag) || $this->via($a[0], [$b[0] ?? null, $c[0] ?? null])) && ($best === null || array_search($best->level, self::LEVELS, true) > array_search('via_birth_name', self::LEVELS, true))) {
            return new Comparison('via_birth_name', $best->similarity ?? null, 'married_name');
        }

        return $best ?? Comparison::missing();
    }

    /** @return list<Prepared> */
    private function variants(string|\DateTimeInterface|null $value): array
    {
        if (!is_string($value)) {
            return [];
        }
        if (isset($this->prepared[$value])) {
            return $this->prepared[$value];
        }
        if (count($this->prepared) >= Comparator::MEMO) {
            $this->prepared = [];
        }
        $variants = $this->parser->variants($value);

        return $this->prepared[$value] = $variants[0]->isEmpty() ? [] : array_map($this->prepare(...), $variants);
    }

    private function prepare(PersonName $name): Prepared
    {
        $sorted = $name->tokens;
        sort($sorted);
        $bag = $this->bag($name->tokens);

        return new Prepared($name, $sorted, $bag, implode(' ', $bag), $this->canon($name->given), $name->birth === [] ? null : $this->bag($name->birth));
    }

    /**
     * @param list<Prepared> $a
     * @param list<Prepared> $b
     */
    private function main(array $a, array $b): Comparison
    {
        // the whole names' similarity decides only levels 7 and 8 and is reported for every level but exact: computed when needed
        $similarity = null;
        $best = 9;
        $pair = [$a[0], $b[0]];
        foreach ($a as $x) {
            foreach ($b as $y) {
                $level = $this->level($x, $y, $a[0], $b[0], $similarity);
                if ($level < $best) {
                    [$best, $pair] = [$level, [$x, $y]];
                    if ($best === 0) {
                        break 2; // nothing comes before exact (and a later pair would not replace it)
                    }
                }
            }
        }
        $level = self::LEVELS[$best];

        return new Comparison($level, $best === 0 ? 1.0 : ($similarity ?? $this->similarity($a[0]->bagText, $b[0]->bagText)), match ($level) {
            'same_tokens' => 'other_order',
            'nickname' => 'nickname',
            // the same family, the given names differ, but one is the other's initial ("J. Kovács"): not the sign of a sibling or twin a rule looks for
            'family_only' => self::initials($pair[0]->canonGiven, $pair[1]->canonGiven) ? 'given_initial' : null,
            default => null,
        }, $this->term($best, $pair[0]->name, $pair[1]));
    }

    /**
     * Whether one side's given names are initials of the other's ("j" for "janos", "j p" for "janos peter").
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function initials(array $a, array $b): bool
    {
        foreach ([[$a, $b], [$b, $a]] as [$short, $long]) {
            if ($short !== [] && count($short) <= count($long) && array_all($short, static fn(string $t): bool => mb_strlen($t) === 1)) {
                $first = array_map(static fn(string $t): string => mb_substr($t, 0, 1), $long);
                if (array_all($short, static fn(string $t): bool => in_array($t, $first, true))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The agreed value of a level whose strength depends on its frequency: the whole name (levels 0-2) or the shared family name (4, 6). */
    private function term(int $level, PersonName $x, Prepared $y): ?string
    {
        if ($level <= 2) {
            return 'n:' . $y->bagText;
        }
        if ($level !== 4 && $level !== 6) {
            return null;
        }
        $shared = array_values(array_intersect($x->family, $y->name->family));
        sort($shared);

        return 'f:' . $shared[0];
    }

    /** @param float|null $similarity the whole names' similarity (of $a and $b, the first readings), filled in when a level reads it */
    private function level(Prepared $x, Prepared $y, Prepared $a, Prepared $b, ?float &$similarity): int
    {
        if ($x->name->tokens === $y->name->tokens) {
            return 0;
        }
        if ($x->sorted === $y->sorted) {
            return 1;
        }
        if ($x->bag === $y->bag) {
            return 2;
        }
        // the levels' order, each similarity computed only when a level still depends on it
        $givenClose = $this->best($x->canonGiven, $y->canonGiven) >= 0.92;
        if (array_intersect($x->name->family, $y->name->family) !== []) {
            return $givenClose ? 4 : 6;
        }
        if ($givenClose && $this->best($x->name->family, $y->name->family) >= 0.92) {
            return 5;
        }

        $similarity ??= $this->similarity($a->bagText, $b->bagText);

        return $similarity >= 0.80 ? 7 : 8;
    }

    /** @param list<Prepared|null> $others */
    private function via(Prepared $a, array $others): bool
    {
        foreach ($others as $other) {
            if ($other === null) {
                continue;
            }
            if (($a->birthBag !== null && $a->birthBag === $other->bag) || ($other->birthBag !== null && $other->birthBag === $a->bag)) {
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
        $nicknames = $this->pack->nicknames;
        foreach ($tokens as $i => $token) {
            $tokens[$i] = $nicknames[$token] ?? $token;
        }

        return $tokens;
    }

    /**
     * @param list<string> $tokens
     * @return list<string> sorted, nickname-canonical, unique
     */
    private function bag(array $tokens): array
    {
        $bag = array_values(array_unique($this->canon($tokens)));
        sort($bag);

        return $bag;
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
                $best = max($best, $this->similarity($x, $y));
            }
        }

        return $best;
    }

    private function similarity(string $a, string $b): float
    {
        $key = $a . "\0" . $b;
        if (isset($this->similar[$key])) {
            return $this->similar[$key];
        }
        if (count($this->similar) >= Comparator::SCALAR_MEMO) {
            $this->similar = [];
        }

        return $this->similar[$key] = Similarity::jaroWinkler($a, $b);
    }
}
