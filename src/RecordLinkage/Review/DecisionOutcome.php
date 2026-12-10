<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/**
 * @experimental Public, but without a BC promise until declared stable. What decide() or undo() did: the pair (a < b), the decision now stored (null after an undo), the one it
 * replaced, whether anything changed (the same decision with the same note on unchanged rows is a no-op: nothing is written, nothing is
 * logged), the stored decision's id, and the decisions it conflicts with plus how the next run resolves the conflict ("different" wins).
 */
final readonly class DecisionOutcome implements \JsonSerializable
{
    /**
     * @param list<array{int|string, int|string}> $conflicts the opposing decisions (pairs of keys), in key order
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public int|string $a,
        public int|string $b,
        public ?ReviewDecision $decision,
        public ?ReviewDecision $previous,
        public bool $changed,
        public ?int $decisionId = null,
        public array $conflicts = [],
        public ?string $explanation = null,
    ) {}

    /** @return array{a: int|string, b: int|string, decision: ?string, previous: ?string, changed: bool, decision_id: ?int, conflicts: list<array{int|string, int|string}>, explanation: ?string} */
    public function toArray(): array
    {
        return [
            'a' => $this->a, 'b' => $this->b, 'decision' => $this->decision?->label(), 'previous' => $this->previous?->label(), 'changed' => $this->changed,
            'decision_id' => $this->decisionId, 'conflicts' => $this->conflicts, 'explanation' => $this->explanation,
        ];
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
