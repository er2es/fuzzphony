<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Parse\PlaceParser;
use Fuzzphony\RecordLinkage\Text\Similarity;

/** @internal Places: equal after the alias map, close spelling, or the same region (when the pack knows both). */
final class PlaceComparator implements Comparator
{
    use RemembersComparisons;

    /** @var array<string, string> a value => its parse (the probe's is read once per lookup) */
    private array $parsed = [];

    public const array LEVELS = ['exact', 'close', 'same_region', 'disagree', Comparison::MISSING];

    private const array PRIORS = ['exact' => [0.80, 0.01], 'close' => [0.08, 0.005], 'same_region' => [0.04, 0.08], 'disagree' => [0.08, 0.905]];

    private readonly PlaceParser $parser;

    public function __construct(LocalePack $pack)
    {
        $this->parser = new PlaceParser($pack);
    }

    /** The content fingerprint of the gazetteer this comparator reads, null without one (part of Weights::hashes()). */
    public function gazetteerFingerprint(): ?string
    {
        return $this->parser->fingerprint();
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
        if (!is_string($probe) || !is_string($candidate)) {
            return Comparison::missing();
        }
        $a = $this->parsed($probe);
        $b = $this->parsed($candidate);
        if ($a === '' || $b === '') {
            return Comparison::missing();
        }
        if ($a === $b) {
            return new Comparison('exact', 1.0);
        }
        $similarity = Similarity::jaroWinkler($a, $b);
        if ($this->parser->hasGazetteer()) {
            // the pack-only reading too: a typo of a historical name (Polsony) stays close to it, as without a gazetteer
            $a = $this->parsed($probe, false);
            $b = $this->parsed($candidate, false);
            $similarity = max($similarity, Similarity::jaroWinkler($a, $b));
        }
        $related = $this->related($probe, $candidate, $similarity);
        if ($related !== null) {
            return $related;
        }
        if ($a === $b) {
            return new Comparison('exact', 1.0); // equal for the pack alone (no gazetteer relation to say otherwise)
        }
        if ($similarity >= 0.90) {
            return new Comparison('close', $similarity);
        }
        $region = $this->parser->region($a);

        return $region !== null && $region === $this->parser->region($b) ? new Comparison('same_region', $similarity) : new Comparison('disagree', $similarity);
    }

    /** With a gazetteer and both places known: the same id, an ancestor (Budapest vs Budapest XI) or a shared containing place; null = decide as without. */
    private function related(string $probe, string $candidate, float $similarity): ?Comparison
    {
        $x = $this->parser->id($probe);
        $y = $x === null ? null : $this->parser->id($candidate);
        if ($x === null || $y === null) {
            return null;
        }
        if ($x === $y) {
            // the same id has the same label, so parse() made both sides equal before this was asked
            return new Comparison('exact', 1.0); // @codeCoverageIgnore
        }
        $up = $this->parser->ancestors($x);
        $other = $this->parser->ancestors($y);
        if (in_array($y, $up, true) || in_array($x, $other, true)) {
            return new Comparison('close', max(0.90, $similarity));
        }

        return array_intersect($up, $other) !== [] ? new Comparison('same_region', $similarity) : null;
    }

    private function parsed(string $value, bool $withGazetteer = true): string
    {
        if (count($this->parsed) >= Comparator::SCALAR_MEMO) {
            $this->parsed = [];
        }

        return $this->parsed[$withGazetteer ? $value : 'plain:' . $value] ??= $this->parser->parse($value, $withGazetteer);
    }
}
