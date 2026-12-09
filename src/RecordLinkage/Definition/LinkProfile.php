<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\RecordLinkage\Scoring\MatchThresholds;

/** @experimental Public, but without a BC promise until declared stable. The fluent builder a profile class receives in build(); see ProfileDefinition. */
final class LinkProfile
{
    /** @var list<string> */
    private array $locales = [];
    /** @var array<string, Comparator> */
    private array $compare = [];
    /** @var list<Block> */
    private array $blocks = [];
    private MatchThresholds $thresholds;
    private int $candidates = ProfileDefinition::DEFAULT_CANDIDATES;
    private ?Dedupe $dedupe = null;
    private ?string $granted = null;
    private ?bool $trigramIndex = null;

    /** @var array<string, Rule> */
    private array $rules = [];

    public function __construct(private readonly string $name, private readonly string $index)
    {
        $this->thresholds = new MatchThresholds();
    }

    public function locales(string ...$locales): self
    {
        $this->locales = array_values($locales);

        return $this;
    }

    /** @param string $field a field (fuzzy) or filter of the index */
    public function compare(string $field, Comparator $comparator): self
    {
        $this->compare[$field] = $comparator;

        return $this;
    }

    public function block(string $key, bool $swapped = false, ?string $with = null): self
    {
        $this->blocks[] = new Block($key, $swapped, $with);

        return $this;
    }

    public function thresholds(float $match = MatchThresholds::DEFAULT_MATCH, float $review = 0.50): self
    {
        $this->thresholds = new MatchThresholds($match, $review);

        return $this;
    }

    /** Candidates fetched per blocking pass. */
    public function candidates(int $perPass): self
    {
        $this->candidates = $perPass;

        return $this;
    }

    public function dedupe(int $maxClusterSize = 50, float $veto = Dedupe::VETO, int $blockCap = 500, string $onChange = Dedupe::KEEP, bool $notes = true, bool $auditChain = true, int $workers = 1): self
    {
        $this->dedupe = new Dedupe($maxClusterSize, $veto, $blockCap, $onChange, $notes, $auditChain, $workers);

        return $this;
    }

    /** The Symfony authorization attribute a viewer needs for this profile (in addition to the three FUZZPHONY_LINK* ones). */
    public function granted(?string $attribute): self
    {
        $this->granted = $attribute;

        return $this;
    }

    /**
     * The text passes' own trigram GINs (over the field and its alsoAgainst field, built by `schema --apply`): on by default for a profile
     * with a text pass. The lookup then reads the rows that hold the name in that field instead of every row `fz` holds it in (a mother's
     * or a place name too): the same candidates, a smaller recheck and cheaper planning; costs disk and write time (docs/benchmarks.md).
     */
    public function trigramIndex(bool $on = true): self
    {
        $this->trigramIndex = $on;

        return $this;
    }

    /** A scoring rule (bonus / penalty, hard evidence, veto), applied after the Fellegi-Sunter sum in the order the rules are added; see Rule. */
    public function rule(string $name, Rule $rule): self
    {
        $this->rules[$name] = $rule;

        return $this;
    }

    public function build(): ProfileDefinition
    {
        return new ProfileDefinition($this->name, $this->index, $this->compare, $this->locales, $this->blocks, $this->thresholds, $this->candidates, $this->dedupe, $this->granted, $this->trigramIndex, $this->rules);
    }
}
