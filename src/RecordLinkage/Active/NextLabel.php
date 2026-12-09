<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

use Fuzzphony\RecordLinkage\Scoring\FieldComparison;

/**
 * @experimental Public, but without a BC promise until declared stable. One pair worth a human label: both keys, the probability, why it
 * was picked and the explained comparator levels (visible fields only). Keys and levels, never a value.
 */
final readonly class NextLabel implements \JsonSerializable
{
    public const string NEAR_MATCH = 'near_match';
    public const string NEAR_REVIEW = 'near_review';
    public const string INSIDE_BAND = 'inside_band';

    /**
     * @param list<FieldComparison> $fields
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public int|string $a,
        public int|string $b,
        public float $probability,
        public string $reason,
        public array $fields,
        public ?int $weightsVersion,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'a' => $this->a, 'b' => $this->b, 'probability' => $this->probability, 'reason' => $this->reason,
            'fields' => array_map(static fn(FieldComparison $f): array => $f->toArray(), $this->fields), 'weights_version' => $this->weightsVersion,
        ];
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
