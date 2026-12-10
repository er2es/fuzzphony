<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

/** @experimental Public, but without a BC promise until declared stable. The explanation of one compared field: its level, the weight in bits (log2 m/u, 0 for missing) and the parameters behind it. */
final readonly class FieldComparison implements \JsonSerializable
{
    /** @internal Built by the engine, not by application code (its parameters may change in a minor release). */
    public function __construct(
        public string $name,
        public string $level,
        public float $weight,
        public float $m,
        public float $u,
        public ?float $similarity = null,
        public ?string $note = null,
    ) {}

    /** @return array{name: string, level: string, weight: float, m: float, u: float, similarity: ?float, note: ?string} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'level' => $this->level, 'weight' => $this->weight, 'm' => $this->m, 'u' => $this->u, 'similarity' => $this->similarity, 'note' => $this->note];
    }

    /** @return array{name: string, level: string, weight: float, m: float, u: float, similarity: ?float, note: ?string} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
