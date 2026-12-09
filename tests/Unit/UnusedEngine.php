<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit;

use Fuzzphony\Core\Analytics\LoggedSearch;
use Fuzzphony\Core\Analytics\QueryStat;
use Fuzzphony\Core\Analytics\RecordStatus;
use Fuzzphony\Core\Analytics\SearchRecord;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\Synonyms;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Inspection\InspectionReport;
use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Query\SearchQuery;
use Fuzzphony\Core\Schema\SchemaPlan;
use Fuzzphony\Core\Search\Explanation;
use Fuzzphony\Core\Search\SearchResult;
use Fuzzphony\Core\Wizard\SourceIntrospector;

/** @internal An engine whose every method throws: a test double extends it and overrides what the test uses. */
abstract class UnusedEngine implements Engine
{
    #[\Override]
    public function resetCaches(): void
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function name(): string
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function introspector(): SourceIntrospector
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function globalSchema(IndexDefinition ...$indexes): SchemaPlan
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function indexSchema(IndexDefinition $index): SchemaPlan
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function dropSchema(IndexDefinition $index): SchemaPlan
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function search(IndexDefinition $index, SearchQuery $query): SearchResult
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function explain(IndexDefinition $index, SearchQuery $query, bool $analyze = false): Explanation
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @param list<int|string|array<array-key, mixed>> $ids
     * @return int number of documents written
     */
    #[\Override]
    public function refresh(IndexDefinition $index, array $ids): int
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @return list<int|string>
     */
    #[\Override]
    public function sourceIds(IndexDefinition $index, int|string|null $after, int $limit): array
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @return int number of documents removed
     */
    #[\Override]
    public function pruneOrphans(IndexDefinition $index, int $batchSize = 5_000): int
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function recordReindex(IndexDefinition $index): void
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function beginRebuild(IndexDefinition $index, bool $resume = false, int|string|null $resumeAfter = null): bool
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @param list<int|string> $ids
     * @return int number of documents written
     */
    #[\Override]
    public function refreshShadow(IndexDefinition $index, array $ids): int
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function finishRebuild(IndexDefinition $index): void
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function abortRebuild(IndexDefinition $index, bool $keepShadow = false): void
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function discardLeftoverRebuild(IndexDefinition $index): bool
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function processQueue(IndexDefinition $index, int $limit): int
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function queueSize(IndexDefinition $index): int
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function operationalStats(IndexDefinition $index): array
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function rebuildRequested(IndexDefinition $index): bool
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function rebuildRequestedSources(IndexDefinition $index): array
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function recordRebuildFailure(IndexDefinition $index, string $message): void
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function inspect(IndexDefinition $index, InspectOptions $options = new InspectOptions()): InspectionReport
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @return int the number of words
     */
    #[\Override]
    public function pruneVocabulary(IndexDefinition $index, array $words = []): int
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function staleVocabularyWords(IndexDefinition $index): int
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function rebuildVocabulary(IndexDefinition $index): int
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function suggestWords(IndexDefinition $index, string $prefix, int $limit): array
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function stemSynonyms(IndexDefinition $index, Synonyms $synonyms): Synonyms
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @param list<SearchRecord> $records
     * @return int the number of records written
     */
    #[\Override]
    public function writeSearchLog(array $records): int
    {
        throw new \LogicException('not used by this test');
    }

    /** @return int the number of records deleted */
    #[\Override]
    public function forgetSearchLog(?string $user, ?string $ip, ?string $query, bool $dryRun): int
    {
        throw new \LogicException('not used by this test');
    }

    #[\Override]
    public function purgeSearchLog(\DateTimeInterface $before, bool $dryRun = false): int
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @return list<QueryStat>
     */
    #[\Override]
    public function topQueries(IndexDefinition $index, \DateTimeInterface $from, ?\DateTimeInterface $to, int $limit, int|string|null $tenant, bool $allTenants): array
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @return list<QueryStat>
     */
    #[\Override]
    public function zeroResultQueries(IndexDefinition $index, \DateTimeInterface $from, ?\DateTimeInterface $to, int $limit, int|string|null $tenant, bool $allTenants): array
    {
        throw new \LogicException('not used by this test');
    }

    /**
     * @return list<LoggedSearch>
     */
    #[\Override]
    public function recentSearches(IndexDefinition $index, \DateTimeInterface $from, ?\DateTimeInterface $to, int $limit, int|string|null $tenant, bool $allTenants, ?string $user, bool $anonymousOnly, ?RecordStatus $status): array
    {
        throw new \LogicException('not used by this test');
    }
}
