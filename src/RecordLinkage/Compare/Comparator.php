<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

/**
 * @internal A comparator turns two raw values into one agreement level out of a finite, ordered list (best first; `missing` is
 * always last and carries no evidence). The shipped priors are the start values of m (P(level | same entity)) and u
 * (P(level | different entities)) for the non-missing levels; each distribution sums to 1 and the Bayes factor m/u decreases
 * along the list.
 */
interface Comparator
{
    /** The most entries a comparator's memo keeps before it starts over (RemembersComparisons). */
    public const int MEMO = 20000;

    /** @return list<string> best first, ending with `missing` */
    public function levels(): array;

    /** @return array<string, array{float, float}> level => [m, u], every level except `missing` */
    public function priors(): array;

    /** $alt is an alternative value of the candidate (a person's birth name); only the person-name comparator uses it. */
    public function compare(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt = null): Comparison;
}
