<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Text\Similarity;

/** @internal Identifiers of one scheme (checksum aware): an equal invalid id is weaker evidence, and a one-edit difference counts only when a checksum explains the typo. */
final class IdentifierComparator implements Comparator
{
    use RemembersComparisons;

    public const array LEVELS = ['exact_valid', 'exact_invalid', 'one_edit', 'same_core', 'disagree', Comparison::MISSING];

    private const array PRIORS = [
        'exact_valid' => [0.85, 0.000001], 'exact_invalid' => [0.03, 0.000001], 'one_edit' => [0.04, 0.00002], 'same_core' => [0.02, 0.0001], 'disagree' => [0.06, 0.999878],
    ];

    public function __construct(private readonly IdScheme $scheme) {}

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
        $a = $this->scheme->normalize($probe);
        $b = $this->scheme->normalize($candidate);
        if ($a === '' || $b === '') {
            return Comparison::missing();
        }
        $aValid = $this->scheme->isValid($a);
        if ($a === $b) {
            return $aValid ? new Comparison('exact_valid', 1.0) : new Comparison('exact_invalid', 1.0, 'checksum_invalid');
        }
        if ((!$aValid || !$this->scheme->isValid($b)) && Similarity::withinOneEdit($a, $b)) {
            return new Comparison('one_edit', null, 'typo');
        }
        $coreA = $this->scheme->core($a);

        if ($coreA !== null && $coreA === $this->scheme->core($b)) {
            return new Comparison('same_core', null, 'same_core');
        }

        // two different identifiers that both pass the checksum: two entities, unless one was replaced (a rule may veto on it)
        return new Comparison('disagree', null, $aValid && $this->scheme->isValid($b) ? 'both_valid' : null);
    }
}
