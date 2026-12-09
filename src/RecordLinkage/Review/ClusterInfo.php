<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/**
 * @experimental Public, but without a BC promise until declared stable. The cluster of a row in the last completed dedupe run: its stable id (a sequence value carried over from run to
 * run), its members' keys in key order and whether the chaining guard cut an edge of the row. Keys only, never a value.
 */
final readonly class ClusterInfo implements \JsonSerializable
{
    /**
     * @param list<int|string> $members
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public int $clusterId,
        public array $members,
        public int $runId,
        public bool $guardCut = false,
    ) {}

    public function size(): int
    {
        return count($this->members);
    }

    /** @return array{cluster_id: int, size: int, members: list<int|string>, run_id: int, guard_cut: bool} */
    public function toArray(): array
    {
        return ['cluster_id' => $this->clusterId, 'size' => $this->size(), 'members' => $this->members, 'run_id' => $this->runId, 'guard_cut' => $this->guardCut];
    }

    /** @return array{cluster_id: int, size: int, members: list<int|string>, run_id: int, guard_cut: bool} */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
