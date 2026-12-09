<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

use Fuzzphony\RecordLinkage\Scoring\FieldComparison;

/**
 * @experimental Public, but without a BC promise until declared stable. One open pair of the review queue: both keys (a < b), the probability the run scored (null for a suspended
 * decision whose pair was not scored), the explanation rebuilt from the stored levels and the pair's own weights version (empty when that
 * version is no longer stored), whether it is an edge the chaining guard cut, and the previous decision when a row changed since a human
 * decided the pair (under `on_change: suspend`). Keys and levels only, never a value.
 */
final readonly class ReviewPair implements \JsonSerializable
{
    /**
     * @param list<FieldComparison> $fields
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public int|string $a,
        public int|string $b,
        public ?float $probability,
        public array $fields,
        public int $runId,
        public ?int $weightsVersion = null,
        public bool $guardCut = false,
        public ?ReviewDecision $previous = null,
    ) {}

    /** @return array{a: int|string, b: int|string, probability: ?float, fields: list<array{name: string, level: string, weight: float, m: float, u: float, similarity: ?float, note: ?string}>, run_id: int, weights_version: ?int, guard_cut: bool, previous: ?string} */
    public function toArray(): array
    {
        return [
            'a' => $this->a, 'b' => $this->b, 'probability' => $this->probability,
            'fields' => array_map(static fn(FieldComparison $f): array => $f->toArray(), $this->fields),
            'run_id' => $this->runId, 'weights_version' => $this->weightsVersion, 'guard_cut' => $this->guardCut, 'previous' => $this->previous?->label(),
        ];
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
