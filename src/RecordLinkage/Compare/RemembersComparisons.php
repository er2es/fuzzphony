<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\Core\Text\CjkTokenizer;

/**
 * @internal A comparator's results remembered by their values: a comparison is a pure function of (probe, candidate, alt), and a lookup
 * compares one probe with many candidates that often share a value (a frequent name, a big city), a training the same pairs per pass.
 * Bounded: the memo starts over at MEMO entries, so a long-lived worker keeps its memory flat. A DateTimeInterface value is computed.
 */
trait RemembersComparisons
{
    /** @var array<string, Comparison> */
    private array $remembered = [];

    private bool $cjkFold = false;

    private bool $cjkZh = false;

    /** The `fold: cjk` option: both values are folded (width forms, hiragana to katakana, no space between Han / kana characters) before they are compared. */
    public function foldCjk(bool $zh = false): static
    {
        $this->cjkFold = true;
        $this->cjkZh = $zh;

        return $this;
    }

    public function compare(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt = null): Comparison
    {
        if (!$this->cjkFold) {
            return $this->remember($probe, $candidate, $alt);
        }
        // joined (`山田 太郎` is `山田太郎`) and spaced (the token order of `太郎 山田`): the better agreement counts
        $joined = $this->remember($this->joined($probe), $this->joined($candidate), $alt === null ? null : CjkTokenizer::linkageText($alt, $this->cjkZh));
        $spaced = $this->remember($this->folded($probe), $this->folded($candidate), $alt === null ? null : CjkTokenizer::fold($alt, $this->cjkZh));
        $levels = $this->levels();
        $rank = static fn(Comparison $c): int => (int) array_search($c->level, $levels, true);

        return $rank($spaced) < $rank($joined) ? $spaced : $joined;
    }

    private function joined(string|\DateTimeInterface|null $value): string|\DateTimeInterface|null
    {
        return is_string($value) ? CjkTokenizer::linkageText($value, $this->cjkZh) : $value;
    }

    private function folded(string|\DateTimeInterface|null $value): string|\DateTimeInterface|null
    {
        return is_string($value) ? CjkTokenizer::fold($value, $this->cjkZh) : $value;
    }

    private function remember(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt): Comparison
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
