<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage;

use Fuzzphony\RecordLinkage\Scoring\FieldComparison;
use Fuzzphony\RecordLinkage\Scoring\Verdict;

/**
 * @experimental Public, but without a BC promise until declared stable. One record of the index that may be the probe's entity: its id (typed as a Hit's), the match probability,
 * the composite similarity (0..1, the evidence of the fields present on both sides as a share of the probe's own, with how many of the probed fields that was), the verdict, the total weight in bits (prior included), one explanation per comparator the viewer may see, and the blocking passes
 * that found it. It carries no value of the probe or of the record.
 */
final readonly class Candidate implements \JsonSerializable
{
    /**
     * @param list<FieldComparison> $fields
     * @param list<string>          $passes
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public string $kind,
        public int|string $id,
        public float $probability,
        public float $similarity,
        public int $comparedFields,
        public int $probedFields,
        public Verdict $verdict,
        public float $weight,
        public array $fields,
        public array $passes,
    ) {}

    /** @return array{kind: string, id: int|string, probability: float, similarity: float, comparedFields: int, probedFields: int, verdict: string, weight: float, fields: list<array{name: string, level: string, weight: float, m: float, u: float, similarity: ?float, note: ?string}>, passes: list<string>} */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'id' => $this->id,
            'probability' => $this->probability,
            'similarity' => $this->similarity,
            'comparedFields' => $this->comparedFields,
            'probedFields' => $this->probedFields,
            'verdict' => $this->verdict->value,
            'weight' => $this->weight,
            'fields' => array_map(static fn(FieldComparison $f): array => $f->toArray(), $this->fields),
            'passes' => $this->passes,
        ];
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
