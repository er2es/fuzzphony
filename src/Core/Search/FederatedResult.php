<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Search;

use Fuzzphony\Core\Ranking\Thresholds;

/**
 * The merged result of a federated search: its hits are plain Hits (`index` is the index each comes from, `mergedScore` the fusion score).
 *
 * @implements \IteratorAggregate<int, Hit>
 */
final readonly class FederatedResult implements \IteratorAggregate, \Countable
{
    /**
     * @param list<Hit>                   $hits     the requested page of the merged list, each with its `mergedScore`
     * @param array<string, SearchResult> $results  each index's own result (its first offset + limit hits, facets, didYouMean, ...), keyed by index name
     * @param list<string>                $warnings those of every index, each prefixed with the index name. Plain text, not HTML.
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public array $hits,
        public array $results,
        /** The sum of the indexes' totals. */
        public int $total,
        /** True when an index hit its candidate limit: display "$total+". */
        public bool $totalIsLowerBound,
        public float $tookMs,
        public array $warnings,
        public int $limit,
        public int $offset,
    ) {}

    /** @return \ArrayIterator<int, Hit> */
    #[\Override]
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->hits);
    }

    #[\Override]
    public function count(): int
    {
        return count($this->hits);
    }

    /**
     * Whether hits follow this page among the ones the search ranked: false at the last page of the candidates, even when
     * `totalIsLowerBound` says there are more matches than candidates (a page asked for directly past them is served by a wider selection, see
     * LimitThresholds::$candidates). The hits that can be read end at 10 000 of an index (Thresholds::MAX_CANDIDATE_LIMIT, also with
     * exactCounts(), whose total counts every match), and a federated search reads at most FederatedSearch::MAX_READ hits of every
     * index, so there is no next page past those (limit() would refuse it); an empty page has no more either.
     */
    public function hasMore(): bool
    {
        $end = $this->offset + count($this->hits);

        return $this->hits !== [] && $end < $this->total && $end < Thresholds::MAX_CANDIDATE_LIMIT && $this->offset + $this->limit < FederatedSearch::MAX_READ;
    }
}
