<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Text\Normalizer;

/** @internal Generic exact field (a code, a category): equal after normalisation, or not. */
final class ExactComparator implements Comparator
{
    use RemembersComparisons;

    public const array LEVELS = ['exact', 'disagree', Comparison::MISSING];

    private const array PRIORS = ['exact' => [0.9, 0.001], 'disagree' => [0.1, 0.999]];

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
        if (!is_string($probe) || !is_string($candidate)) {
            return Comparison::missing();
        }
        $a = Normalizer::normalize($probe);
        $b = Normalizer::normalize($candidate);
        if ($a === '' || $b === '') {
            return Comparison::missing();
        }

        return new Comparison($a === $b ? 'exact' : 'disagree', $a === $b ? 1.0 : null);
    }
}
