<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/**
 * @experimental Public, but without a BC promise until declared stable. One step of why a row is in its cluster (incremental linkage): what happened
 * (`create`, `join`, `merge`, `split`, `leave`, `delete`), the cluster id after it, which event caused it (`new`, `update`, `recheck`, `delete`), the
 * deciding edge (the other row's key, the probability and the weights version that scored it; a row that moved because another one did has none) and
 * where it came from (`i` = an incremental event). Keys, ids and numbers only, never a value.
 */
final readonly class MembershipStep implements \JsonSerializable
{
    /** @internal Built by the engine, not by application code (its parameters may change in a minor release). */
    public function __construct(
        public int $seq,
        public string $at,
        public string $action,
        public ?int $clusterId,
        public string $event,
        public int|string|null $other,
        public ?float $probability,
        public ?int $weightsVersion,
        public string $origin,
    ) {}

    /** @return array{seq: int, at: string, action: string, cluster_id: int|null, event: string, other: int|string|null, probability: float|null, weights_version: int|null, origin: string} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['seq' => $this->seq, 'at' => $this->at, 'action' => $this->action, 'cluster_id' => $this->clusterId, 'event' => $this->event, 'other' => $this->other, 'probability' => $this->probability, 'weights_version' => $this->weightsVersion, 'origin' => $this->origin];
    }
}
