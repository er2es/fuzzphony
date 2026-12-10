<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

/**
 * @experimental Public, but without a BC promise until declared stable. What the tuning advisor found (LinkQuery::advise()): the label counts,
 * the numbers at the current and at the recommended thresholds, the sweep, and the limits of the evidence. It only describes; nothing is applied.
 */
final readonly class Advice implements \JsonSerializable
{
    /**
     * @param array{same: int, different: int, used: int, unusable: int}                                   $labels
     * @param array{match: float, review: float}                                                           $current
     * @param array{match: array<string, mixed>, review: array<string, mixed>}                               $atCurrent  match and review rows (counts, precision, recall, Wilson bounds)
     * @param array{match: float|null, review: float|null}                                                 $recommended null: no threshold meets the target on this evidence
     * @param list<array<string, mixed>>                                                                    $sweep
     * @param list<string>                                                                                  $notes
     */
    public function __construct(
        public array $labels,
        public bool $enough,
        public array $current,
        public array $atCurrent,
        public array $recommended,
        public array $sweep,
        public array $notes,
        public float $targetPrecision,
        public float $targetRecall,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'labels' => $this->labels, 'enough_labels' => $this->enough, 'target' => ['precision' => $this->targetPrecision, 'recall' => $this->targetRecall],
            'current' => $this->current, 'at_current' => $this->atCurrent, 'recommended' => $this->recommended, 'sweep' => $this->sweep, 'notes' => $this->notes,
        ];
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
