<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

/**
 * @internal A comparator's results remembered by their values: a comparison is a pure function of (probe, candidate, alt), and a lookup
 * compares one probe with many candidates that often share a value (a frequent name, a big city), a training the same pairs per pass.
 * Bounded: the memo starts over at MEMO entries, so a long-lived worker keeps its memory flat. A DateTimeInterface value is computed.
 */
trait RemembersComparisons
{
    /** @var array<string, Comparison> */
    private array $remembered = [];

    public function compare(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt = null): Comparison
    {
        if ($probe instanceof \DateTimeInterface || $candidate instanceof \DateTimeInterface) {
            return $this->compute($probe, $candidate, $alt);
        }
        $key = ($probe ?? "\0") . "\x1F" . ($candidate ?? "\0") . "\x1F" . ($alt ?? "\0");
        if (isset($this->remembered[$key])) {
            return $this->remembered[$key];
        }
        if (count($this->remembered) >= Comparator::MEMO) {
            $this->remembered = [];
        }

        return $this->remembered[$key] = $this->compute($probe, $candidate, $alt);
    }

    abstract private function compute(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt): Comparison;
}
