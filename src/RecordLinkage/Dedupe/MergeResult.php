<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

/** @internal (experimental) The result of ConstrainedMerge::run(). */
final readonly class MergeResult
{
    /**
     * @param list<list<string>>                 $clusters  clusters of two rows or more, each in member order, ordered by their first member
     * @param list<array{string, string, float}> $rejected  match edges the guard cut (a, b, P), in the order they were tried
     * @param list<array{string, string}>        $conflicts "same" decisions that could not be applied (a "different" decision, the veto or the cap)
     */
    public function __construct(
        public array $clusters,
        public array $rejected,
        public array $conflicts,
    ) {}
}
