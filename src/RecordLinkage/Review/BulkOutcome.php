<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/**
 * @experimental Public, but without a BC promise until declared stable. What LinkQuery::decideWhere() selected and (when applied) did: the number
 * of pairs the conditions select, a seeded sample of their keys (never values), the probability range, and for an applied call how many
 * decisions changed, how many pairs were skipped (a row gone or erased since the review run) and how many conflict with other decisions.
 */
final readonly class BulkOutcome implements \JsonSerializable
{
    /**
     * @param list<array{int|string, int|string}> $sample
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public bool $applied,
        public bool $undo,
        public ReviewDecision $decision,
        public int $selected,
        public array $sample,
        public ?float $minProbability,
        public ?float $maxProbability,
        public int $changed = 0,
        public int $skipped = 0,
        public int $conflicts = 0,
    ) {}

    /** @return array<string, mixed> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'applied' => $this->applied, 'undo' => $this->undo, 'decision' => $this->decision->label(), 'selected' => $this->selected, 'sample' => $this->sample,
            'min_probability' => $this->minProbability, 'max_probability' => $this->maxProbability,
            'changed' => $this->changed, 'skipped' => $this->skipped, 'conflicts' => $this->conflicts,
        ];
    }
}
