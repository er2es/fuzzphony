<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Incremental;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\RunContext;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\Incremental;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Store\LinkageTables;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsProvider;

/**
 * @internal (experimental) Incremental linkage of the profiles with `dedupe.incremental` (spec: incremental 2-4), as system on the admin connection:
 * one cycle per profile and tenant pulls what changed in the sidecar and runs the events (EventProcessor), inside a time slice.
 *
 *   dirty     ledger rows marked for a re-check (a decision, a forced replay) first
 *   changes   sidecar rows whose fingerprint differs from the ledger: from the watermark minus the overlap (window), or everywhere after a reindex,
 *             on the first cycle of a tenant, or after a replay from nothing; more than max_backlog of them = parked, "run a batch" (above that size a batch is cheaper)
 *   deletes   every `delete_every` seconds: ledger rows whose source row is gone or erased
 *   failed    rows whose event failed before, last (they never take the time of the others) and after a pause that grows with every failure in a row
 *   state     the watermark moves to the newest indexed_at seen once the scan is drained; the batch swap resets it to its own (DedupeRun)
 *
 * Events run in transactions of `batch` rows under the profile's mutation lock (try-lock: a busy tenant is skipped, never waited for).
 */
final readonly class IncrementalRun
{
    /** The pages the scans read (rows per statement). */
    private const int PAGE = 500;

    private Names $names;
    private DedupeRun $dedupe;

    public function __construct(
        private Fuzzphony $fuzzphony,
        private Connection $connection,
        private ProfileRegistry $profiles,
        private WeightsProvider $weights,
        private Pepper $pepper = new Pepper(),
    ) {
        $engine = $fuzzphony->engine();
        if (!$engine instanceof PostgresEngine) {
            throw new InvalidConfiguration(sprintf('Record linkage needs the PostgreSQL engine, got %s.', $engine::class));
        }
        $this->names = $engine->names();
        $this->dedupe = new DedupeRun($fuzzphony, $connection, $profiles, $weights, $pepper);
    }

    /** @return list<string> the profiles that opted in */
    public function profiles(): array
    {
        return array_keys(array_filter($this->profiles->all(), static fn(ProfileDefinition $p): bool => $p->dedupe?->incremental !== null));
    }

    /** Whether the profile's index is tenant scoped (no tenants then means "nothing to do", not "the one unscoped run"). */
    public function scoped(string $profile): bool
    {
        return $this->fuzzphony->definition($this->profiles->get($profile)->index)->tenant !== null;
    }

    public function config(string $profile): Incremental
    {
        return $this->profiles->get($profile)->dedupe->incremental ?? throw new InvalidQuery(sprintf('Linkage profile "%s" is not incremental: set `dedupe.incremental: true`.', $profile));
    }

    /** @return list<int|string> the tenants with rows (empty without tenant scoping) */
    public function tenants(string $profile): array
    {
        return $this->dedupe->tenants($profile);
    }

    /**
     * One cycle: the dirty rows, the changes, the deletes (each as far as the slice allows).
     *
     * @param float|null $slice seconds (default: the profile's `slice`)
     *
     * @throws InvalidQuery a profile that is not incremental
     */
    public function cycle(string $profile, int|string|null $tenant, ?float $slice = null): CycleResult
    {
        return EngineFailure::around('linkage incremental cycle', fn(): CycleResult => $this->cycleGuarded($profile, $tenant, $slice), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /**
     * One cycle: the dirty rows, the changes, the deletes (each as far as the slice allows).
     *
     * @param float|null $slice seconds (default: the profile's `slice`)
     */
    private function cycleGuarded(string $profile, int|string|null $tenant, ?float $slice = null): CycleResult
    {
        [$x, $inc] = $this->context($profile, $tenant);
        $started = hrtime(true);
        $budget = $slice ?? $inc->slice;
        $due = static fn(): bool => (hrtime(true) - $started) / 1e9 >= $budget;
        $scan = new ChangeScan($x);
        $c = $this->connection;
        $tt = ['t' => $x->tenantKey];
        $c->execute(sprintf('INSERT INTO %s (tenant) VALUES (:t) ON CONFLICT (tenant) DO NOTHING', $x->t('state')), $tt);
        $state = $c->fetchAll(sprintf('SELECT CAST(watermark AS text) AS wm, CAST(reindexed_seen AS text) AS seen, (deletes_at IS NULL OR deletes_at < now() - make_interval(secs => %d)) AS deletes_due, parked, (cycle_at IS NOT NULL AND cycle_at > now() - make_interval(secs => %d)) AS recent FROM %s WHERE tenant = :t', $inc->deleteEvery, $inc->deleteEvery, $x->t('state')), $tt)[0];
        $result = new CycleResult();
        try {
            $x->model = ($x->weights)();
        } catch (LinkageNotTrained) {
            $this->park($x, 'no active weights', 0);

            return $result->parked('no active weights');
        }
        $processor = new EventProcessor($x, $x->model);
        $reindexed = $c->fetchValue(sprintf('SELECT CAST(reindexed_at AS text) FROM %s WHERE index_name = :i', $this->names->meta()), ['i' => $x->index->name]);
        $reindexed = $reindexed === null ? null : Coerce::str($reindexed);
        $full = $state['wm'] === null || ($reindexed !== null && ($state['seen'] === null || $c->fetchValue('SELECT CAST(:a AS timestamptz) > CAST(:b AS timestamptz)', ['a' => $reindexed, 'b' => Coerce::str($state['seen'])]) === true));
        $from = $full ? null : $c->fetchValue('SELECT CAST(CAST(:w AS timestamptz) - make_interval(secs => ' . $inc->overlap . ') AS text)', ['w' => Coerce::str($state['wm'])]);
        $from = $from === null ? null : Coerce::str($from);
        $busy = false;

        $retries = $scan->failed($c, self::PAGE); // read before this cycle's own failures, run last

        // 1 dirty rows, each once
        $after = null;
        while (!$due()) {
            $keys = $scan->dirty($c, self::PAGE, $after);
            if ($keys === [] || !$this->run($x, $processor, $keys, $inc, $result)) {
                $busy = $keys !== [];
                break;
            }
            $after = $keys[count($keys) - 1];
        }
        // 2 the changes, after the backlog check
        $drained = false;
        if (!$busy && !$due()) {
            if ($inc->maxBacklog !== 0 && $state['parked'] !== null && $state['recent'] === true && $state['parked'] === 'backlog') {
                return $result->parked('backlog');
            }
            $target = $scan->latest($c);
            $limit = $inc->maxBacklog ?? $inc->backlogLimit(0);
            $backlog = $scan->count($c, $from, $target, $limit > 0 ? $limit : \PHP_INT_MAX - 1);
            if ($inc->maxBacklog === null && $backlog > $limit) { // more than the least limit: only now the size of the index matters, which takes a count of all its rows
                $limit = $inc->backlogLimit($scan->rows($c));
                $backlog = $scan->count($c, $from, $target, $limit);
            }
            if ($limit > 0 && $backlog > $limit) {
                $this->park($x, 'backlog', $backlog);

                return $result->parked('backlog', $backlog);
            }
            $after = null;
            while (true) {
                $page = $scan->changed($c, $from, $target, self::PAGE, $after);
                if ($page === []) {
                    $drained = true;
                    break;
                }
                $after = $page[count($page) - 1];
                if (!$this->run($x, $processor, array_column($page, 0), $inc, $result)) {
                    $busy = true;
                    break;
                }
                if ($due()) {
                    break;
                }
            }
            if ($drained) {
                $c->execute(
                    sprintf('UPDATE %s SET watermark = coalesce(CAST(:w AS timestamptz), now()), reindexed_seen = coalesce(CAST(:r AS timestamptz), reindexed_seen), parked = NULL, backlog = 0 WHERE tenant = :t', $x->t('state')),
                    $tt + ['w' => $target, 'r' => $full ? $reindexed : null],
                );
            }
        }
        // 3 deletes
        if (!$busy && $state['deletes_due'] === true && !$due()) {
            $all = true;
            while (true) {
                $keys = $scan->deleted($c, self::PAGE);
                if ($keys === []) {
                    break;
                }
                if (!$this->run($x, $processor, $keys, $inc, $result) || $due()) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                $c->execute(sprintf('UPDATE %s SET deletes_at = now() WHERE tenant = :t', $x->t('state')), $tt);
            }
        }
        // 4 the rows that failed before
        if (!$busy && $retries !== [] && !$due()) {
            $busy = !$this->run($x, $processor, $retries, $inc, $result);
        }
        $c->execute(
            sprintf('UPDATE %s SET cycle_at = now(), stats = CAST(:s AS jsonb) WHERE tenant = :t', $x->t('state')),
            $tt + ['s' => RunContext::encode($result->toArray() + ['at' => gmdate('c')])],
        );

        return $busy ? $result->busy() : $result;
    }

    /**
     * Processes the given keys as events (the same path a cycle takes): the CLI replay and the tests call it for a handful of keys.
     *
     * @param list<string> $keys
     *
     * @return array<string, int> the outcomes (new, update, recheck, delete, unchanged, absent)
     *
     * @throws InvalidQuery a profile that is not incremental, no weights
     */
    public function events(string $profile, int|string|null $tenant, array $keys): array
    {
        return $this->runner($profile, $tenant)($keys);
    }

    /**
     * The event runner of a profile and tenant, built once (comparators, locale pack, weights): the benchmarks time single events through it.
     *
     * @return \Closure(list<string>): array<string, int> the outcomes of the given keys, one transaction
     *
     * @throws InvalidQuery a profile that is not incremental, no weights
     */
    public function runner(string $profile, int|string|null $tenant): \Closure
    {
        [$x, $inc] = $this->context($profile, $tenant);
        $x->model = ($x->weights)();
        $processor = new EventProcessor($x, $x->model);

        return fn(array $keys): array => $this->runKeys($x, $processor, $keys, $inc);
    }

    /**
     * Moves the tenant's watermark back to $since (a replay: the next cycle looks at everything indexed after it) and, with $force, marks the rows
     * indexed after it dirty so they are processed again even when their fingerprint did not change. Without $since: forgets the watermark (the next
     * cycle compares every row).
     *
     * @return int the ledger rows marked dirty
     */
    public function reset(string $profile, int|string|null $tenant, ?\DateTimeInterface $since = null, bool $force = false): int
    {
        return EngineFailure::around('linkage incremental reset', fn(): int => $this->resetGuarded($profile, $tenant, $since, $force), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /**
     * Moves the tenant's watermark back to $since (a replay: the next cycle looks at everything indexed after it) and, with $force, marks the rows
     * indexed after it dirty so they are processed again even when their fingerprint did not change. Without $since: forgets the watermark (the next
     * cycle compares every row).
     *
     * @return int the ledger rows marked dirty
     */
    private function resetGuarded(string $profile, int|string|null $tenant, ?\DateTimeInterface $since = null, bool $force = false): int
    {
        [$x] = $this->context($profile, $tenant);
        $tt = ['t' => $x->tenantKey];
        $this->connection->execute(sprintf('INSERT INTO %s (tenant) VALUES (:t) ON CONFLICT (tenant) DO NOTHING', $x->t('state')), $tt);
        $this->connection->execute(sprintf('UPDATE %s SET watermark = CAST(:w AS timestamptz), parked = NULL, backlog = 0 WHERE tenant = :t', $x->t('state')), $tt + ['w' => $since?->format('Y-m-d H:i:s.uP')]);
        if (!$force) {
            return 0;
        }
        $sidecar = $x->names->sidecar($x->index);

        return $this->connection->execute(
            sprintf('UPDATE %s r SET fp = NULL, fp_version = DEFAULT WHERE r.tenant = :t AND EXISTS (SELECT 1 FROM %s s WHERE s.id = r.id AND %s%s)', $x->t('rows'), $sidecar, $x->fingerprints->tenantCondition('w'), $since === null ? '' : ' AND s.indexed_at > CAST(:since AS timestamptz)'),
            $tt + $x->tenantParams('w') + ($since === null ? [] : ['since' => $since->format('Y-m-d H:i:s.uP')]),
        );
    }

    /**
     * What the doctor shows per tenant: the state row and the ledger numbers.
     *
     * @return array<string, mixed>
     */
    public function status(string $profile, int|string|null $tenant): array
    {
        return EngineFailure::around('linkage incremental status', fn(): array => $this->statusGuarded($profile, $tenant), 'Check the database connection and the linkage tables (fuzzphony:schema --apply, fuzzphony:doctor).');
    }

    /**
     * What the doctor shows per tenant: the state row and the ledger numbers.
     *
     * @return array<string, mixed>
     */
    private function statusGuarded(string $profile, int|string|null $tenant): array
    {
        [$x] = $this->context($profile, $tenant);
        $row = $this->connection->fetchAll(sprintf('SELECT CAST(watermark AS text) AS watermark, parked, backlog, CAST(cycle_at AS text) AS cycle_at, CAST(stats AS text) AS stats FROM %s WHERE tenant = :t', $x->t('state')), ['t' => $x->tenantKey])[0] ?? [];
        $row['rows'] = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE tenant = :t', $x->t('rows')), ['t' => $x->tenantKey]));
        $row['dirty'] = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s WHERE tenant = :t AND fp IS NULL', $x->t('rows')), ['t' => $x->tenantKey]));

        return $row;
    }

    /**
     * @param array<array-key, mixed> $keys
     *
     * @return array<string, int>
     */
    private function runKeys(RunContext $x, EventProcessor $processor, array $keys, Incremental $inc): array
    {
        $list = [];
        foreach ($keys as $key) {
            $list[] = Coerce::str($key);
        }
        $result = new CycleResult();
        $this->run($x, $processor, $list, $inc, $result);

        return $result->counts;
    }

    /**
     * Runs the keys in transactions of `batch` events under the tenant's mutation lock. A busy lock stops the cycle (false); a transaction that fails is
     * redone one key at a time and the failing key is counted (its ledger row stays, so a later cycle tries it again).
     *
     * @param list<string> $keys
     */
    private function run(RunContext $x, EventProcessor $processor, array $keys, Incremental $inc, CycleResult $result): bool
    {
        foreach (array_chunk($keys, max(1, $inc->batch)) as $chunk) {
            try {
                $counts = $this->transaction($x, $processor, $chunk);
            } catch (\Exception $e) {
                self::rethrowIfFatal($e);
                if (count($chunk) === 1) {
                    $result->failed($e);
                    $this->retry($x, $chunk[0]);
                    continue;
                }
                $each = [];
                foreach ($chunk as $key) {
                    try {
                        $one = $this->transaction($x, $processor, [$key]);
                        if ($one === null) {
                            // the lock this cycle held a moment ago was taken by another process between the two attempts
                            return false; // @codeCoverageIgnore
                        }
                        $each[] = $one;
                    } catch (\Exception $inner) {
                        self::rethrowIfFatal($inner);
                        $result->failed($inner);
                        $this->retry($x, $key);
                    }
                }
                $counts = $this->merge($each);
            }
            if ($counts === null) {
                return false;
            }
            $result->add($counts);
        }

        return true;
    }

    /** One bad key is counted and retried; a lost connection (SQLSTATE class 08, 53, 57) or a shutdown would fail every key after it the same way: it stops the cycle. PHP Errors are never caught. */
    private static function rethrowIfFatal(\Exception $e): void
    {
        $state = ErrorSummary::sqlState($e);
        if ($state !== null && preg_match('/^(08|53|57)/', $state) === 1) {
            throw $e;
        }
    }

    /** A failed key is marked (fp NULL and the failures in a row), so a later cycle tries it again even when the change scan's watermark has passed it. */
    private function retry(RunContext $x, string $key): void
    {
        try {
            Ledger::markFailed($this->connection, new LinkageTables($x->names, $x->profile, $x->index), $x->tenantKey, $key);
        } catch (\Exception) {
            // the mark is best effort: the failure itself is already counted
        }
    }

    /**
     * @param list<array<string, int>> $counts
     *
     * @return array<string, int>
     */
    private function merge(array $counts): array
    {
        $sum = [];
        foreach ($counts as $one) {
            foreach ($one as $k => $n) {
                $sum[$k] = ($sum[$k] ?? 0) + $n;
            }
        }

        return $sum;
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, int>|null null when the tenant's lock is taken (a batch swap, a forget, a decision)
     */
    private function transaction(RunContext $x, EventProcessor $processor, array $keys): ?array
    {
        $busy = false;
        $counts = $this->connection->transactional(function (Connection $c) use ($x, $processor, $keys, &$busy): array {
            if ($c->fetchValue('SELECT pg_try_advisory_xact_lock(hashtextextended(:k, 0))', ['k' => DedupeRun::mutationLock($x->names, $x->profile->name, $x->tenantKey)]) !== true) {
                $busy = true;

                return [];
            }

            return $processor->process($c, $keys);
        });

        return $busy ? null : $counts;
    }

    private function park(RunContext $x, string $why, int $backlog): void
    {
        $this->connection->execute(
            sprintf('INSERT INTO %1$s (tenant, parked, backlog, cycle_at) VALUES (:t, :p, :b, now()) ON CONFLICT (tenant) DO UPDATE SET parked = EXCLUDED.parked, backlog = EXCLUDED.backlog, cycle_at = now()', $x->t('state')),
            ['t' => $x->tenantKey, 'p' => $why, 'b' => $backlog],
        );
    }

    /** @return array{RunContext, Incremental} */
    private function context(string $name, int|string|null $tenant): array
    {
        $profile = $this->profiles->get($name);
        $dedupe = $profile->dedupe ?? throw new InvalidQuery(sprintf('Linkage profile "%s" has no dedupe: add `dedupe: true` (or a map) to the profile.', $profile->name));
        $inc = $dedupe->incremental ?? throw new InvalidQuery(sprintf('Linkage profile "%s" is not incremental: set `dedupe.incremental: true`.', $profile->name));
        $index = $this->fuzzphony->definition($profile->index);
        if ($index->tenant !== null && $tenant === null) {
            throw InvalidQuery::missingTenant($index->name);
        }
        if ($index->tenant === null && $tenant !== null) {
            throw InvalidQuery::unexpectedTenant($index->name);
        }
        if ($index->tenant !== null && $tenant !== null) {
            $normal = $index->filter($index->tenant)->type->normalize($tenant, $index->tenant);
            $tenant = is_int($normal) || is_string($normal) ? $normal : (string) $normal;
        }
        $tenantKey = Weights::tenantKey($tenant);
        if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL AND to_regclass(:m) IS NOT NULL', ['t' => $this->names->linkageDedupe($profile->name, 'state'), 'm' => $this->names->linkageMeta()]) !== true) {
            throw new InvalidConfiguration(sprintf('The incremental tables of linkage profile "%s" are missing: run bin/console fuzzphony:schema --apply.', $profile->name));
        }
        $pack = PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths());
        $comparators = ComparatorFactory::build($profile, $pack);
        $weights = function () use ($profile, $index, $tenant, $comparators): Weights {
            $active = $this->weights->active($profile->name, $tenant) ?? throw LinkageNotTrained::forProfile($profile->name, $index->tenant !== null);
            $problems = ProfileValidator::modelProblems($comparators, $active->model);
            if ($problems === [] && $active->hashes !== []) {
                $problems = ProfileValidator::hashProblems(Weights::hashes($profile, $comparators), $active->hashes);
            }
            if ($problems !== []) {
                throw LinkageNotTrained::stale($profile->name, $problems);
            }

            return $active;
        };

        return [new RunContext($this->connection, $this->names, $profile, $dedupe, $index, $tenant, $tenantKey, $pack, $comparators, $weights, new DedupeOptions(), null, $this->pepper), $inc];
    }

    /** What a cycle's failure is called in the log: the class and SQLSTATE, never a value. */
    public static function describe(\Throwable $e): string
    {
        return ErrorSummary::forOperator($e, false);
    }
}
