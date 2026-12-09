<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Exception\DedupeRefused;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Scoring\Scorer;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsProvider;

/**
 * @internal (experimental) The batch deduplication run of a profile (spec 13), one tenant at a time, as system on the admin connection.
 *
 *   K keys     the sidecar streamed by id (a keyset cursor), block keys per row in PHP (BlockKeys) into an UNLOGGED per-run table;
 *              keys on the erasure block list are skipped
 *   P pairs    one set-based self-join per key kind into an UNLOGGED per-run table: blocks of 2..block_cap rows, a larger block split by
 *              the birth year, a still larger one skipped (counted: giant blocks); pairs never cross tenants (one tenant per run)
 *   S score    the pairs streamed in key order with both rows' compared columns, scored in PHP exactly as match() scores row b for a probe
 *              of row a's values (same Probe, comparators, Scorer and weights); kept: edges P >= review with at least 2 compared fields
 *              present on both sides (a row of empty fields never forms an edge) and vetoes P < veto
 *   C cluster  connected components of the match edges and the applied "same" decisions, each through ConstrainedMerge (cap, veto,
 *              cannot-link); the review band, the guard-cut edges and the suspended decisions -> the next review queue
 *   R swap     ONE transaction under the per-(profile, tenant) mutation lock: keys erased during the run are filtered out, cluster ids
 *              are carried over by the largest overlap (__cluster_ids records gone/merged ids), the live members and review queue are
 *              replaced, the run is marked done. Readers see the previous completed run until the commit, then this one.
 *
 * Every batch commits with the run's cursor; `resume` continues an unfinished run where it stopped and gives the same result as an
 * uninterrupted run (UNLOGGED tables emptied by a crash are detected by their row count and that phase is redone). One run per profile
 * and tenant at a time (a session advisory lock). Nothing here reads a column the profile does not compare.
 */
final class DedupeRun
{
    /** How long before the run's start the watermark lies (transactions that began earlier commit later; incremental spec 2.1). */
    public const int WATERMARK_OVERLAP = 300;
    /** Runs kept per tenant (their rows; only the last done run keeps its pairs). */
    public const int KEEP_RUNS = 10;

    private readonly Names $names;

    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        private readonly Connection $connection,
        private readonly ProfileRegistry $profiles,
        private readonly WeightsProvider $weights,
        /** the application secret of the erasure digest (GDPR review M3) */
        private readonly Pepper $pepper = new Pepper(),
    ) {
        $engine = $fuzzphony->engine();
        if (!$engine instanceof PostgresEngine) {
            throw new InvalidConfiguration(sprintf('Record linkage needs the PostgreSQL engine, got %s.', $engine::class));
        }
        $this->names = $engine->names();
    }

    /** The lock key every mutation of a profile's clusters for one tenant takes (batch swap now; incremental and forget later). */
    public static function mutationLock(Names $names, string $profile, string $tenantKey): string
    {
        return $names->linkageLockKey('lk-inc', $profile, $tenantKey);
    }

    /**
     * The tenants with rows in the profile's index, in order (empty without tenant scoping).
     *
     * @return list<int|string>
     */
    public function tenants(string $profile): array
    {
        $index = $this->fuzzphony->definition($this->profiles->get($profile)->index);
        if ($index->tenant === null) {
            return [];
        }
        $column = 's.' . FilterCompiler::column($index->tenant);

        return array_map(
            static fn(array $row): int|string => is_int($row['t']) ? $row['t'] : Coerce::str($row['t']),
            $this->connection->fetchAll(sprintf('SELECT DISTINCT %1$s AS t FROM %2$s s WHERE %1$s IS NOT NULL ORDER BY 1', $column, $this->names->sidecar($index))),
        );
    }

    /**
     * Runs (or resumes) the dedupe of one profile for one tenant (null on an index without tenant scoping).
     *
     * @param (\Closure(string, int): void)|null $progress called after each committed batch with the phase and its count so far
     *
     * @throws DedupeRefused     another run is running, an unfinished run waits, the tables are missing
     * @throws LinkageNotTrained no (or stale) active weights for the tenant
     * @throws InvalidQuery      a profile without dedupe, a tenant that does not fit the index
     */
    public function run(string $name, int|string|null $tenant, DedupeOptions $options = new DedupeOptions(), ?\Closure $progress = null): DedupeResult
    {
        return EngineFailure::around('linkage dedupe run', fn(): DedupeResult => $this->runGuarded($name, $tenant, $options, $progress), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /**
     * Runs (or resumes) the dedupe of one profile for one tenant (null on an index without tenant scoping).
     *
     * @param (\Closure(string, int): void)|null $progress called after each committed batch with the phase and its count so far
     * @throws LinkageNotTrained no (or stale) active weights for the tenant
     * @throws InvalidQuery      a profile without dedupe, a tenant that does not fit the index
     */
    private function runGuarded(string $name, int|string|null $tenant, DedupeOptions $options = new DedupeOptions(), ?\Closure $progress = null): DedupeResult
    {
        $profile = $this->profiles->get($name);
        $dedupe = $profile->dedupe ?? throw new InvalidQuery(sprintf('Linkage profile "%s" has no dedupe: add `dedupe: true` (or a map) to the profile.', $profile->name));
        $index = $this->fuzzphony->definition($profile->index);
        $tenant = $this->tenant($index, $tenant);
        $tenantKey = Weights::tenantKey($tenant);
        if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL AND to_regclass(:m) IS NOT NULL', ['t' => $this->names->linkageDedupe($profile->name, 'runs'), 'm' => $this->names->linkageMeta()]) !== true) {
            throw new DedupeRefused(sprintf('The dedupe tables of linkage profile "%s" are missing: run bin/console fuzzphony:schema --apply.', $profile->name));
        }
        $this->pepper->assert($this->connection, $this->names, true);
        $lock = $this->names->linkageLockKey('linkage-dedupe', $profile->name, $tenantKey);
        if ($this->connection->fetchValue('SELECT pg_try_advisory_lock(hashtextextended(:key, 0))', ['key' => $lock]) !== true) {
            throw new DedupeRefused(sprintf('A dedupe run of linkage profile "%s"%s is already running.', $profile->name, $tenantKey === '' ? '' : ' for this tenant'));
        }
        try {
            $pack = PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths());
            $comparators = ComparatorFactory::build($profile, $pack);
            $weights = fn(): Weights => $this->activeWeights($profile, $index, $tenant, $comparators);

            return (new DedupeTask($this->connection, $this->names, $profile, $dedupe, $index, $tenant, $tenantKey, $pack, $comparators, $weights, $options, $progress, $this->pepper))->execute();
        } finally {
            $this->connection->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:key, 0))', ['key' => $lock]);
        }
    }

    /**
     * The child of a parallel run (the console command's hidden --score-part): scores one partition of the tenant's running run. It takes
     * no run lock (the parent holds it) and writes only its partition's rows.
     *
     * @throws DedupeRefused no run is in its score phase
     */
    public function scorePart(string $name, int|string|null $tenant, ScorePartition $part, DedupeOptions $options = new DedupeOptions()): void
    {
        $profile = $this->profiles->get($name);
        $dedupe = $profile->dedupe ?? throw new InvalidQuery(sprintf('Linkage profile "%s" has no dedupe: add `dedupe: true` (or a map) to the profile.', $profile->name));
        $index = $this->fuzzphony->definition($profile->index);
        $tenant = $this->tenant($index, $tenant);
        $pack = PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths());
        $comparators = ComparatorFactory::build($profile, $pack);
        $weights = fn(): Weights => $this->activeWeights($profile, $index, $tenant, $comparators);
        (new DedupeTask($this->connection, $this->names, $profile, $dedupe, $index, $tenant, Weights::tenantKey($tenant), $pack, $comparators, $weights, $options, null, $this->pepper))->scorePart($part);
    }

    /**
     * The tenant's active weights, refused like a lookup when there are none or they do not fit the profile.
     *
     * @param array<string, Working> $comparators
     */
    private function activeWeights(ProfileDefinition $profile, IndexDefinition $index, int|string|null $tenant, array $comparators): Weights
    {
        $weights = $this->weights->active($profile->name, $tenant) ?? throw LinkageNotTrained::forProfile($profile->name, $index->tenant !== null);
        $problems = ProfileValidator::modelProblems($comparators, $weights->model);
        if ($problems === [] && $weights->hashes !== []) {
            $problems = ProfileValidator::hashProblems(Weights::hashes($profile, $comparators), $weights->hashes);
        }
        if ($problems !== []) {
            throw LinkageNotTrained::stale($profile->name, $problems);
        }

        return $weights;
    }

    private function tenant(IndexDefinition $index, int|string|null $tenant): int|string|null
    {
        if ($index->tenant !== null && $tenant === null) {
            throw InvalidQuery::missingTenant($index->name);
        }
        if ($index->tenant === null && $tenant !== null) {
            throw InvalidQuery::unexpectedTenant($index->name);
        }
        if ($index->tenant === null || $tenant === null) {
            return null;
        }
        $normal = $index->filter($index->tenant)->type->normalize($tenant, $index->tenant);

        return is_int($normal) || is_string($normal) ? $normal : (string) $normal;
    }
}
