<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Parse\DateParser;
use Fuzzphony\RecordLinkage\Parse\PartialDate;

/** @internal Dates (string in the pack's formats, or a DateTimeInterface). An unparsable value is `missing` with the note `unparsable`. */
final class DateComparator implements Comparator
{
    use RemembersComparisons;

    public const array LEVELS = ['exact', 'swapped', 'one_off', 'same_year_month', 'same_year', 'disagree', Comparison::MISSING];

    private const array PRIORS = [
        'exact' => [0.72, 0.0001], 'swapped' => [0.03, 0.0001], 'one_off' => [0.06, 0.004], 'same_year_month' => [0.01, 0.0012],
        'same_year' => [0.05, 0.013], 'disagree' => [0.13, 0.9816],
    ];

    private readonly DateParser $parser;

    public function __construct(LocalePack $pack)
    {
        $this->parser = new DateParser($pack);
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

    #[\Override]
    private function compute(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt): Comparison
    {
        if ($probe === null || $candidate === null || $probe === '' || $candidate === '') {
            return Comparison::missing();
        }
        $a = $this->parser->parse($probe);
        $b = $this->parser->parse($candidate);
        if ($a === null || $b === null) {
            return Comparison::missing('unparsable');
        }
        if ($a->year === $b->year && $a->month === $b->month && $a->day === $b->day) {
            return new Comparison('exact');
        }
        if ($a->isFull() && $b->isFull()) {
            if ($a->year === $b->year && $a->day === $b->month && $a->month === $b->day) {
                return new Comparison('swapped', null, 'swapped_day_month');
            }
            if ($this->oneOff($a, $b)) {
                return new Comparison('one_off', null, 'one_component_off');
            }
        }
        // the years apart, for a rule (a veto on dates far apart); the levels do not read it
        $apart = (float) abs($a->year - $b->year);
        if ($a->year !== $b->year) {
            return new Comparison('disagree', null, null, null, $apart);
        }

        return new Comparison($a->month !== null && $a->month === $b->month ? 'same_year_month' : 'same_year', null, null, null, $apart);
    }

    /** Exactly one of year, month, day differs, by one unit or by one digit. */
    private function oneOff(PartialDate $a, PartialDate $b): bool
    {
        $pairs = [[$a->year, $b->year, 4], [$a->month, $b->month, 2], [$a->day, $b->day, 2]];
        $differing = array_values(array_filter($pairs, static fn(array $p): bool => $p[0] !== $p[1]));
        if (count($differing) !== 1) {
            return false;
        }
        [$x, $y, $width] = $differing[0];
        if (abs((int) $x - (int) $y) === 1) {
            return true;
        }
        $digitsX = str_pad((string) $x, $width, '0', STR_PAD_LEFT);
        $digitsY = str_pad((string) $y, $width, '0', STR_PAD_LEFT);

        return count(array_diff_assoc(str_split($digitsX), str_split($digitsY))) === 1;
    }
}
