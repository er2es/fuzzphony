<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

/** @internal The result of scoring one pair: total weight in bits (prior included), the match probability and one explanation per field. */
final readonly class Score implements \JsonSerializable
{
    /** @param list<FieldComparison> $fields */
    public function __construct(
        public float $weight,
        public float $probability,
        public array $fields,
    ) {}

    /** @return array{weight: float, probability: float, fields: list<array{name: string, level: string, weight: float, m: float, u: float, similarity: ?float, note: ?string}>} */
    public function toArray(): array
    {
        return ['weight' => $this->weight, 'probability' => $this->probability, 'fields' => array_map(static fn(FieldComparison $f): array => $f->toArray(), $this->fields)];
    }

    /** @return array{weight: float, probability: float, fields: list<array{name: string, level: string, weight: float, m: float, u: float, similarity: ?float, note: ?string}>} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
