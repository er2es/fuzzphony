<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Text\Normalizer;
use Fuzzphony\RecordLinkage\Text\Similarity;

/** @internal Generic text field: exact, Jaro-Winkler 0.92 / 0.80, disagree. */
final class StringComparator implements Comparator
{
    use RemembersComparisons;

    public const array LEVELS = ['exact', 'close', 'similar', 'disagree', Comparison::MISSING];

    private const array PRIORS = ['exact' => [0.5, 0.005], 'close' => [0.2, 0.005], 'similar' => [0.1, 0.03], 'disagree' => [0.2, 0.96]];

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
        if ($a === $b) {
            return new Comparison('exact', 1.0);
        }
        $similarity = Similarity::jaroWinkler($a, $b);

        return new Comparison($similarity >= 0.92 ? 'close' : ($similarity >= 0.80 ? 'similar' : 'disagree'), $similarity);
    }
}
