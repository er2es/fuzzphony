<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Analytics\RecordStatus;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\Synonyms;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Inspection\InspectionReport;
use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Query\SearchQuery;
use Fuzzphony\Core\Schema\SchemaPlan;
use Fuzzphony\Core\Search\Explanation;
use Fuzzphony\Core\Search\SearchResult;
use Fuzzphony\Core\Wizard\SourceIntrospector;
use Fuzzphony\Engine\Postgres\Inspection\ManyProbe;
use Fuzzphony\Engine\Postgres\Inspection\PostgresInspector;
use Fuzzphony\Engine\Postgres\Inspection\SourceProbe;
use Fuzzphony\Engine\Postgres\Schema\IndexRequirements;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\Search\FacetRunner;
use Fuzzphony\Engine\Postgres\Search\SearchRunner;
use Fuzzphony\Engine\Postgres\Wizard\PostgresIntrospector;

/**
 * The PostgreSQL engine: the facade of the services that do the work.
 *
 *   SearchRunner       the search: statements, relaxation, facets, rescue, hits (Search/)
 *   SearchSession      the connection of the searches and their pg_trgm settings
 *   TextConfigCache    what the process remembers about the text search configuration and the sidecar
 *   VocabularyService  the vocabulary and the did-you-mean lookup
 *   IndexMaintenance   refresh, source ids, orphans, the queue, the rebuild records
 *   SearchLogRepository / PostgresInspector / PostgresSchemaGenerator   the search log, the doctor, the DDL
 *
 * @internal
 */
final readonly class PostgresEngine implements Engine
{
    private Names $names;
    private PostgresSchemaGenerator $schema;
    private EngineGuard $guard;
    private TextConfigCache $caches;
    private VocabularyService $vocabulary;
    private SearchRunner $searches;
    private IndexMaintenance $maintenance;
    private PostgresIntrospector $introspector;
    private SearchSession $session;

    /**
     * @param string $extensionSchema schema of the pg_trgm and unaccent extensions
     * @param string $schema          schema of Fuzzphony's own tables, functions and text search configurations
     * @param bool   $searchLog       whether the schema includes the search log table (and the doctor checks it)
     * @param int    $searchLogRetentionDays the age after which the doctor suggests purging log rows
     * @param IndexRequirements|null $indexRequirements (experimental) extra sidecar indexes record linkage asks for (LinkageIndexes)
     */
    public function __construct(
        private Connection $connection,
        string $extensionSchema = 'public',
        string $schema = 'public',
        private MetricsCollector $metrics = new NullMetricsCollector(),
        private bool $searchLog = false,
        private int $searchLogRetentionDays = 90,
        ?IndexRequirements $indexRequirements = null,
    ) {
        $this->names = new Names($extensionSchema, $schema);
        $this->introspector = new PostgresIntrospector($connection, $schema);
        $this->schema = new PostgresSchemaGenerator($this->names, $searchLog, $indexRequirements);
        $this->guard = new EngineGuard($metrics);
        $this->session = $session = new SearchSession($connection, $this->guard);
        $this->caches = new TextConfigCache($connection, $this->names, $this->guard);
        $this->vocabulary = new VocabularyService($connection, $this->names, $session, $this->guard);
        $this->searches = new SearchRunner($connection, $this->names, $session, $this->caches, $this->vocabulary, new FacetRunner($session), $this->guard);
        $this->maintenance = new IndexMaintenance($connection, $this->names, $this->schema, new ShadowRebuild($connection, $this->schema), $this->guard);
    }

    /**
     * Forgets what this engine remembered for the life of the process: which words the text search configuration reduces
     * to nothing (stop words), the stems of the words of the synonyms, the expanders built from them and the synonyms'
     * digests. They hold as long as the text search configuration does not change, which a long-lived process cannot
     * know. A long-lived worker keeps them on purpose (the prepared synonym lookup and the stop-word answers would
     * otherwise be paid again on every request), so nothing calls this by itself: an application that changes the text
     * search configuration or a dictionary while its process runs calls it, or restarts the process. It also forgets which
     * vocabulary tables the did-you-mean lookup has found readable, so a table created or dropped since is looked at again.
     */
    #[\Override]
    public function resetCaches(): void
    {
        $this->vocabulary->reset();
        $this->caches->reset();
    }

    #[\Override]
    public function name(): string
    {
        return 'postgresql';
    }

    #[\Override]
    public function introspector(): SourceIntrospector
    {
        return $this->introspector;
    }

    #[\Override]
    public function globalSchema(IndexDefinition ...$indexes): SchemaPlan
    {
        return $this->schema->global(...$indexes);
    }

    #[\Override]
    public function indexSchema(IndexDefinition $index): SchemaPlan
    {
        if ($index->isMultiSource() || $index->hasReturnable()) {
            SourceProbe::assertColumns($this->connection, $index);
        }
        if ($index->hasMany()) {
            ManyProbe::assertColumns($this->connection, $index);
        }

        return $this->schema->index($index);
    }

    #[\Override]
    public function dropSchema(IndexDefinition $index): SchemaPlan
    {
        return $this->schema->drop($index);
    }

    /** @internal the connection the engine runs on (record linkage reads its weights table and plans its statements with it) */
    public function connection(): Connection
    {
        return $this->connection;
    }

    /** @internal the names of Fuzzphony's objects (record linkage builds its statements with them) */
    public function names(): Names
    {
        return $this->names;
    }

    /**
     * @internal One statement of record linkage on the search connection, at the word similarity its `<%` comparisons need (set
     * transaction-locally, the previous value put back, as for a search). A failure is an EngineFailure that carries the exception
     * class and SQLSTATE, never the driver's message (it could quote a bound value).
     *
     * @param array<string, scalar|null> $params
     *
     * @return list<array<string, mixed>>
     */
    public function linkageRows(string $sql, array $params, float $wordSimilarity): array
    {
        return $this->guard->run('linkage', fn(): array => $this->session->fetch($sql, $params, $wordSimilarity, SearchSession::WORD_SIMILARITY, true), Hints::INDEX);
    }

    /** @internal */
    public function schemaGenerator(): PostgresSchemaGenerator
    {
        return $this->schema;
    }

    #[\Override]
    public function search(IndexDefinition $index, SearchQuery $query): SearchResult
    {
        return $this->searches->search($index, $query);
    }

    #[\Override]
    public function explain(IndexDefinition $index, SearchQuery $query, bool $analyze = false): Explanation
    {
        return $this->searches->explain($index, $query, $analyze);
    }

    #[\Override]
    public function refresh(IndexDefinition $index, array $ids): int
    {
        return $this->maintenance->refresh($index, $ids);
    }

    #[\Override]
    public function sourceIds(IndexDefinition $index, int|string|null $after, int $limit): array
    {
        return $this->maintenance->sourceIds($index, $after, $limit);
    }

    #[\Override]
    public function pruneOrphans(IndexDefinition $index, int $batchSize = 5_000): int
    {
        return $this->maintenance->pruneOrphans($index, $batchSize);
    }

    #[\Override]
    public function recordReindex(IndexDefinition $index): void
    {
        $this->maintenance->recordReindex($index);
    }

    #[\Override]
    public function rebuildVocabulary(IndexDefinition $index): int
    {
        return $this->vocabulary->rebuild($index);
    }

    #[\Override]
    public function pruneVocabulary(IndexDefinition $index, array $words = []): int
    {
        return $this->vocabulary->prune($index, $words);
    }

    #[\Override]
    public function staleVocabularyWords(IndexDefinition $index): int
    {
        return $this->vocabulary->stale($index);
    }

    #[\Override]
    public function suggestWords(IndexDefinition $index, string $prefix, int $limit): array
    {
        return $this->vocabulary->words($index, $prefix, $limit);
    }

    /**
     * @internal the vocabulary words each word may be a mistyped form of (VocabularyService::near())
     *
     * @param list<string> $words
     *
     * @return array<string, array<string, int>>
     */
    public function nearWords(IndexDefinition $index, array $words): array
    {
        return $this->vocabulary->near($index, $words);
    }

    #[\Override]
    public function stemSynonyms(IndexDefinition $index, Synonyms $synonyms): Synonyms
    {
        return $this->caches->stemSynonyms($index, $synonyms);
    }

    #[\Override]
    public function beginRebuild(IndexDefinition $index, bool $resume = false, int|string|null $resumeAfter = null): bool
    {
        return $this->maintenance->beginRebuild($index, $resume, $resumeAfter);
    }

    #[\Override]
    public function refreshShadow(IndexDefinition $index, array $ids): int
    {
        return $this->maintenance->refreshShadow($index, $ids);
    }

    #[\Override]
    public function finishRebuild(IndexDefinition $index): void
    {
        $this->maintenance->finishRebuild($index);
    }

    #[\Override]
    public function abortRebuild(IndexDefinition $index, bool $keepShadow = false): void
    {
        $this->maintenance->abortRebuild($index, $keepShadow);
    }

    #[\Override]
    public function discardLeftoverRebuild(IndexDefinition $index): bool
    {
        return $this->maintenance->discardLeftoverRebuild($index);
    }

    #[\Override]
    public function processQueue(IndexDefinition $index, int $limit): int
    {
        return $this->maintenance->processQueue($index, $limit);
    }

    #[\Override]
    public function queueSize(IndexDefinition $index): int
    {
        return $this->maintenance->queueSize($index);
    }

    #[\Override]
    public function operationalStats(IndexDefinition $index): array
    {
        return $this->maintenance->operationalStats($index);
    }

    #[\Override]
    public function rebuildRequestedSources(IndexDefinition $index): array
    {
        return $this->maintenance->rebuildRequestedSources($index);
    }

    #[\Override]
    public function rebuildRequested(IndexDefinition $index): bool
    {
        return $this->maintenance->rebuildRequested($index);
    }

    #[\Override]
    public function recordRebuildFailure(IndexDefinition $index, string $message): void
    {
        $this->maintenance->recordRebuildFailure($index, $message);
    }

    #[\Override]
    public function writeSearchLog(array $records): int
    {
        return $this->guard->run('search log', fn(): int => $this->searchLog()->write($records), Hints::SEARCH_LOG);
    }

    #[\Override]
    public function purgeSearchLog(\DateTimeInterface $before, bool $dryRun = false): int
    {
        return $this->guard->run('search log', fn(): int => $this->searchLog()->purge($before, $dryRun), Hints::SEARCH_LOG);
    }

    #[\Override]
    public function forgetSearchLog(?string $user, ?string $ip, ?string $query, bool $dryRun): int
    {
        return $this->guard->run('search log', fn(): int => $this->searchLog()->forget($user, $ip, $query, $dryRun), Hints::SEARCH_LOG);
    }

    #[\Override]
    public function topQueries(IndexDefinition $index, \DateTimeInterface $from, ?\DateTimeInterface $to, int $limit, int|string|null $tenant, bool $allTenants): array
    {
        return $this->guard->run('search log', fn(): array => $this->searchLog()->top($index->name, $from, $to, $limit, $allTenants ? null : $tenant, false), Hints::SEARCH_LOG);
    }

    #[\Override]
    public function zeroResultQueries(IndexDefinition $index, \DateTimeInterface $from, ?\DateTimeInterface $to, int $limit, int|string|null $tenant, bool $allTenants): array
    {
        return $this->guard->run('search log', fn(): array => $this->searchLog()->top($index->name, $from, $to, $limit, $allTenants ? null : $tenant, true), Hints::SEARCH_LOG);
    }

    #[\Override]
    public function recentSearches(IndexDefinition $index, \DateTimeInterface $from, ?\DateTimeInterface $to, int $limit, int|string|null $tenant, bool $allTenants, ?string $user, bool $anonymousOnly, ?RecordStatus $status): array
    {
        return $this->guard->run('search log', fn(): array => $this->searchLog()->recent($index->name, $from, $to, $limit, $allTenants ? null : $tenant, $user, $anonymousOnly, $status), Hints::SEARCH_LOG);
    }

    #[\Override]
    public function inspect(IndexDefinition $index, InspectOptions $options = new InspectOptions()): InspectionReport
    {
        return $this->guard->run(
            'inspection',
            fn(): InspectionReport => new PostgresInspector($this->connection, $this->schema, $this->searchLog, $this->searchLogRetentionDays)->inspect($index, $options),
            'Check that this connection can read the catalog and the source.',
        );
    }

    private function searchLog(): SearchLogRepository
    {
        return new SearchLogRepository($this->connection, $this->names);
    }
}
