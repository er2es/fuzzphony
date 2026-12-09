<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/** @experimental Public, but without a BC promise until declared stable. Why a row is in its cluster: the steps of its membership (incremental linkage), oldest first; empty when it only ever was in batch clusters. */
final readonly class MembershipTrail implements \JsonSerializable
{
    /**
     * @param list<MembershipStep> $steps
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(public array $steps) {}

    /** @return list<MembershipStep> */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->steps;
    }
}
