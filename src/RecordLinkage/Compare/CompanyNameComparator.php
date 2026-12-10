<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Parse\CompanyName;
use Fuzzphony\RecordLinkage\Parse\CompanyNameParser;
use Fuzzphony\RecordLinkage\Text\Similarity;

/** @internal Company names: the core (legal form and stop words removed) and the legal form are separate pieces of evidence. */
final class CompanyNameComparator implements Comparator, TermFrequency
{
    use RemembersComparisons;

    /** @var array<string, CompanyName> a value => its parse (the probe's is read once per lookup) */
    private array $parsed = [];

    public const array LEVELS = ['core_same_form', 'core_form_differs', 'token_set', 'close', 'disagree', Comparison::MISSING];

    private const array PRIORS = [
        'core_same_form' => [0.55, 0.00005], 'core_form_differs' => [0.20, 0.0002], 'token_set' => [0.10, 0.001], 'close' => [0.08, 0.005], 'disagree' => [0.07, 0.99375],
    ];

    private readonly CompanyNameParser $parser;

    public function __construct(LocalePack $pack)
    {
        $this->parser = new CompanyNameParser($pack);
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

    /** The core name (legal form and stop words removed). */
    #[\Override]
    public function terms(string $value): array
    {
        $name = $this->parser->parse($value);

        return $name->isEmpty() ? [] : ['c:' . $name->coreText()];
    }

    #[\Override]
    private function compute(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, ?string $alt): Comparison
    {
        if (!is_string($probe) || !is_string($candidate)) {
            return Comparison::missing();
        }
        $a = $this->parsed($probe);
        $b = $this->parsed($candidate);
        if ($a->isEmpty() || $b->isEmpty()) {
            return Comparison::missing();
        }
        if ($a->core === $b->core) {
            $term = 'c:' . $b->coreText();

            return $a->form === $b->form ? new Comparison('core_same_form', 1.0, null, $term) : new Comparison('core_form_differs', 1.0, 'legal_form_differs', $term);
        }
        $jaccard = Similarity::jaccard($a->core, $b->core);
        $jaroWinkler = Similarity::jaroWinkler($a->coreText(), $b->coreText());
        if ($jaccard >= 0.8) {
            return new Comparison('token_set', $jaccard);
        }

        return $jaroWinkler >= 0.90 ? new Comparison('close', $jaroWinkler) : new Comparison('disagree', $jaroWinkler);
    }

    private function parsed(string $value): CompanyName
    {
        if (count($this->parsed) >= Comparator::MEMO) {
            $this->parsed = [];
        }

        return $this->parsed[$value] ??= $this->parser->parse($value);
    }
}
