<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Exception\RebuildAlreadyRunning;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\Schema\SharedWatch;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal The zero-downtime reindex of PostgresEngine (ADR 0008). A full rebuild fills a second
 * table (Names::shadow()) through its own refresh function while searches keep reading the live
 * one. A row trigger logs every change to the live table meanwhile (Names::changes()). finish()
 * refreshes the logged ids into the rebuild in batches, then takes ACCESS EXCLUSIVE on the live
 * table, which waits for every transaction that wrote it (so the log is complete), refreshes the
 * rest and swaps the tables in the same transaction. One rebuild per index at a time: a
 * session-level advisory lock, held from begin() until finish() or abort(). A logged id whose
 * writer has not committed yet is locked (the log's ON CONFLICT DO UPDATE): the batches skip it,
 * the final catch-up under the lock takes it.
 *
 * A full run notes when it started (the database clock); when it succeeds (the swap, or the orphan
 * pruning that ends a full in-place run, see complete()) it completes the rebuild request a
 * TRUNCATE queued before that. Nothing is deleted before: a run that fails or is killed keeps the job.
 */
final class ShadowRebuild
{
    /** Logged ids refreshed per statement while catching up outside the swap lock. */
    private const int CATCH_UP_BATCH = 5_000;

    /** At most this many batches before the swap: the rest (a write rate above the batch rate) is refreshed under the lock. */
    private const int CATCH_UP_MAX_BATCHES = 20;

    /**
     * How long the swap waits for the live table's lock. Above deadlock_timeout (1s by default):
     * PostgreSQL cancels an autovacuum that blocks the lock only after that.
     */
    private const string LOCK_TIMEOUT = '3s';

    /** Swap attempts after the first one that timed out on the lock. */
    private const int SWAP_RETRIES = 5;

    private const string LOCK_NOT_AVAILABLE = '55P03';

    private readonly Names $names;

    /** @var array<string, string> when the full run of each index in this process started, by index name */
    private array $started = [];

    /** @var \Closure(int): void */
    private readonly \Closure $pause;

    /** @param (\Closure(int): void)|null $pause sleeps the given microseconds between swap attempts */
    public function __construct(
        private readonly Connection $connection,
        private readonly PostgresSchemaGenerator $schema,
        private readonly string $lockTimeout = self::LOCK_TIMEOUT,
        ?\Closure $pause = null,
    ) {
        $this->names = $schema->names();
        $this->pause = $pause ?? usleep(...);
    }

    /**
     * Takes the lock and starts (or, with $resume, continues) the rebuild; false, with the lock
     * released, when the run must write the live index in place. A per-source run (onlySource) is
     * always in place and keeps the lock for the whole run: the caller releases it with abort($index, true). Inside a caller transaction it
     * is always false (nothing is locked or created): the batches and the swap would join that
     * transaction, which would hold the swap's ACCESS EXCLUSIVE lock until the caller commits.
     */
    public function begin(IndexDefinition $index, bool $resume, int|string|null $resumeAfter = null): bool
    {
        unset($this->started[$index->name]);
        if ($this->inTransaction()) {
            return false;
        }
        if (!(bool) $this->connection->fetchValue('SELECT pg_try_advisory_lock(hashtextextended(:key, 0))', ['key' => $this->names->rebuildLockKey($index)])) {
            throw new RebuildAlreadyRunning(sprintf('A rebuild of "%s" is already running.', $index->name));
        }
        try {
            if (!$resume) {
                // this full run (also when it falls back to in place) completes the requests queued before now
                $this->start($index);
            }
            $shadow = $resume ? $this->leftOver($index) : $this->possible($index);
            if ($shadow && $resume) {
                $this->assertResumable($index, $resumeAfter);
            }
            if ($shadow && !$resume) {
                // its lock conflicts with every writer's: it must not queue them behind a long transaction
                $this->onLiveTable($index, fn(Connection $c): int => $c->execute($this->schema->beginRebuild($index)), 'rebuild of "%s" did not start', 'Nothing was changed: run it again.');
            }
        } catch (\Throwable $e) {
            $this->unlock($index);

            throw $e;
        }
        if (!$shadow && $index->onlySource === null) {
            $this->unlock($index);
        }

        return $shadow;
    }

    /** @param list<int|string> $ids */
    public function refresh(IndexDefinition $index, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return Coerce::int($this->connection->fetchValue(
            sprintf('SELECT %s(CAST(:ids AS %s[]))', $this->names->shadowRefreshFunction($index), Types::id($index->idType)),
            ['ids' => Sql::arrayLiteral($ids)],
        ));
    }

    /**
     * Throws, keeping the rebuild and the lock (the caller aborts with $keepShadow, or calls this
     * again), when the swap fails; on a lock timeout only after SWAP_RETRIES more attempts, each
     * after one more batch and a back-off.
     */
    public function finish(IndexDefinition $index): void
    {
        foreach ($this->schema->shadowIndexes($index) as $sql) {
            $this->connection->execute($sql);
        }
        $batches = 0;
        do {
            $taken = $this->batch($index);
        } while ($taken === self::CATCH_UP_BATCH && ++$batches < self::CATCH_UP_MAX_BATCHES);
        for ($attempt = 0; ($timedOut = $this->swap($index)) !== null; ++$attempt) {
            if ($attempt === self::SWAP_RETRIES) {
                throw new EngineFailure(sprintf(
                    'Fuzzphony rebuild of "%1$s" failed: the swap could not lock %2$s within %3$s, %4$d times (long transactions or autovacuum hold it). The rebuild was kept: run "fuzzphony:reindex %1$s --from=<the last id it printed>" to resume it, or without --from to start over.',
                    $index->name,
                    $this->names->sidecar($index),
                    $this->lockTimeout,
                    self::SWAP_RETRIES + 1,
                ), previous: $timedOut);
            }
            $this->batch($index);
            ($this->pause)(self::backoff($attempt, mt_rand() / mt_getrandmax()));
        }
        unset($this->started[$index->name]);
        $this->unlock($index);
    }

    /** Microseconds to wait before swap attempt $attempt + 2: 0.1 s doubling, plus up to as much jitter ($random: 0 to 1). */
    public static function backoff(int $attempt, float $random): int
    {
        return (int) ((100_000 << $attempt) * (1 + $random));
    }

    /** The end of a full in-place run (its orphans are pruned): completes the rebuild request queued before it started. */
    public function complete(IndexDefinition $index): void
    {
        $this->completeRequest($this->connection, $index);
        unset($this->started[$index->name]);
    }

    /** Releases the lock even when discarding fails: on a lock timeout the rebuild is left over, whole. */
    public function abort(IndexDefinition $index, bool $keepShadow): void
    {
        unset($this->started[$index->name]);
        try {
            if (!$keepShadow) {
                $this->onLiveTable($index, fn(Connection $c): int => $c->execute($this->schema->discardRebuild($index)), 'could not discard the rebuild of "%s"', 'The rebuild is left over (see "fuzzphony:doctor"): the next full reindex replaces it.');
            }
        } finally {
            $this->unlock($index);
        }
    }

    /**
     * Whether this session is inside a transaction block, from SQL (the Connection port cannot
     * tell): a transaction-local setting outlives its statement only inside one.
     */
    private function inTransaction(): bool
    {
        $this->connection->fetchValue("SELECT set_config('fuzzphony.transaction_probe', 'on', true)");

        return $this->connection->fetchValue("SELECT current_setting('fuzzphony.transaction_probe', true)") === 'on';
    }

    /**
     * Discards a leftover rebuild (its table, change log or trigger) in one transaction under the
     * transaction-level rebuild lock: a running rebuild holds the session lock, so it is left alone.
     */
    public function discardLeftover(IndexDefinition $index): bool
    {
        // the start of a full in-place run
        $this->start($index);

        return $this->onLiveTable($index, function (Connection $c) use ($index): bool {
            if ($c->fetchValue('SELECT pg_try_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => $this->names->rebuildLockKey($index)]) !== true) {
                return false;
            }
            $leftOver = $c->fetchValue(
                'SELECT to_regclass(:shadow) IS NOT NULL OR to_regclass(:changes) IS NOT NULL OR EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = to_regclass(:sidecar) AND tgname = :trigger)',
                [
                    'shadow' => $this->names->shadow($index),
                    'changes' => $this->names->changes($index),
                    'sidecar' => $this->names->sidecar($index),
                    'trigger' => $this->names->trackFunctionName($index),
                ],
            ) === true;
            if ($leftOver) {
                $c->execute($this->schema->discardRebuild($index));
            }

            return $leftOver;
        }, 'could not discard the rebuild of "%s" a failed run left over', 'Nothing was changed: run it again.');
    }

    /** A resume from an id the leftover rebuild never reached would swap a partial index in. */
    private function assertResumable(IndexDefinition $index, int|string|null $resumeAfter): void
    {
        $max = $this->connection->fetchValue(sprintf('SELECT max(id) FROM %s', $this->names->shadow($index)));
        if ($max === null) {
            throw new EngineFailure(sprintf('Fuzzphony rebuild of "%s" cannot be resumed: the leftover rebuild is empty.', $index->name) . self::startOver($index));
        }
        // an integer key is ordered like the source; a text key may sort differently in PHP and in the database, so it is not compared
        if ($resumeAfter !== null && is_int($resumeAfter) && Coerce::int($max) < $resumeAfter) {
            throw new EngineFailure(sprintf('Fuzzphony rebuild of "%s" cannot be resumed from %d: the leftover rebuild reaches id %d, not %d (swapping it in would lose the documents between).', $index->name, $resumeAfter, Coerce::int($max), $resumeAfter) . self::startOver($index, Coerce::int($max)));
        }
    }

    private static function startOver(IndexDefinition $index, ?int $from = null): string
    {
        return "\n" . 'Hint: ' . ($from === null ? '' : sprintf('use --from=%d, or ', $from)) . sprintf('run "fuzzphony:reindex %s" without --from to start over.', $index->name);
    }

    /** A resumed run continues the rebuild a failed run left behind. */
    private function leftOver(IndexDefinition $index): bool
    {
        return (bool) $this->connection->fetchValue(
            'SELECT to_regclass(:shadow) IS NOT NULL AND to_regclass(:changes) IS NOT NULL',
            ['shadow' => $this->names->shadow($index), 'changes' => $this->names->changes($index)],
        );
    }

    /**
     * Whether this role can build next to the live table (create tables in Fuzzphony's schema;
     * drop and replace the live one: its owner or a member of the owning role), hand the rebuild
     * to the live table's owner (ALTER TABLE ... OWNER TO: SET membership, CREATE on the schema for
     * the owner; SET membership is PostgreSQL 16+, plain membership before) and schema --apply
     * created the rebuild's functions. NULL (no live table) counts as no.
     */
    private function possible(IndexDefinition $index): bool
    {
        if ($index->onlySource !== null) {
            return false; // one source is rebuilt in place: its rows are deleted and written again, not swapped
        }

        return (bool) $this->connection->fetchValue(
            <<<'SQL'
                SELECT has_schema_privilege(:schema, 'CREATE')
                   AND has_schema_privilege(c.relowner, :owner_schema, 'CREATE')
                   AND pg_has_role(c.relowner, 'USAGE')
                   AND pg_has_role(c.relowner, CASE WHEN current_setting('server_version_num')::integer >= 160000 THEN 'SET' ELSE 'MEMBER' END)
                   AND to_regprocedure(:refresh) IS NOT NULL
                   AND to_regprocedure(:track) IS NOT NULL
                FROM pg_class AS c
                WHERE c.oid = to_regclass(:sidecar)
                SQL,
            [
                'schema' => $this->names->schema,
                'owner_schema' => $this->names->schema,
                'refresh' => sprintf('%s(%s[])', $this->names->shadowRefreshFunction($index), Types::id($index->idType)),
                'track' => $this->names->trackFunction($index) . '()',
                'sidecar' => $this->names->sidecar($index),
            ],
        );
    }

    private function batch(IndexDefinition $index): int
    {
        return $this->connection->transactional(fn(Connection $c): int => $this->catchUp($c, $index, self::CATCH_UP_BATCH));
    }

    /** One swap attempt; the lock timeout when it could not take the lock (nothing changed), null when it swapped. */
    private function swap(IndexDefinition $index): ?\Throwable
    {
        try {
            $this->connection->transactional(function (Connection $c) use ($index): void {
                $this->limitLockWait($c);
                // waits for every transaction that wrote the live table: after it, the log is complete
                $c->execute(sprintf('LOCK TABLE %s, %s IN ACCESS EXCLUSIVE MODE', $this->names->sidecar($index), $this->names->shadow($index)));
                $this->catchUp($c, $index, null);
                $c->execute($this->schema->swap($index));
                $this->completeRequest($c, $index);
            });
        } catch (\Throwable $e) {
            if (!self::lockNotAvailable($e)) {
                throw $e;
            }
            return $e;
        }

        return null;
    }

    /**
     * Runs $work in a transaction that waits at most the lock timeout for a lock, like the swap:
     * DDL on the live table must not queue the index's searches or writes behind a long
     * transaction. On a lock timeout the transaction rolled back (nothing changed): throws
     * "Fuzzphony <$failed, with the index name>: ... <$then>".
     *
     * @template T
     *
     * @param \Closure(Connection): T $work
     *
     * @return T
     */
    private function onLiveTable(IndexDefinition $index, \Closure $work, string $failed, string $then): mixed
    {
        try {
            return $this->connection->transactional(function (Connection $c) use ($work): mixed {
                $this->limitLockWait($c);

                return $work($c);
            });
        } catch (\Throwable $e) {
            if (!self::lockNotAvailable($e)) {
                throw $e;
            }

            throw new EngineFailure(sprintf(
                'Fuzzphony %s: it could not lock %s within %s (long transactions or autovacuum hold it). %s',
                sprintf($failed, $index->name),
                $this->names->sidecar($index),
                $this->lockTimeout,
                $then,
            ), previous: $e);
        }
    }

    /** For the rest of the transaction $c is in. */
    private function limitLockWait(Connection $c): void
    {
        $c->execute(sprintf('SET LOCAL lock_timeout = %s', Sql::string($this->lockTimeout)));
    }

    /** SQLSTATE 55P03, from PDO (the code) or DBAL (getSQLState()), anywhere in the chain. */
    private static function lockNotAvailable(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $state = $cause instanceof \PDOException ? $cause->getCode() : (method_exists($cause, 'getSQLState') ? $cause->getSQLState() : null);
            if ($state === self::LOCK_NOT_AVAILABLE) {
                return true;
            }
        }

        return false;
    }

    /** Refreshes up to $limit logged ids (null: all) into the rebuild, in one statement: a failed refresh keeps them logged. */
    private function catchUp(Connection $c, IndexDefinition $index, ?int $limit): int
    {
        $changes = $this->names->changes($index);
        $sql = sprintf(
            <<<'SQL'
                WITH batch AS (
                    DELETE FROM %1$s%2$s
                    RETURNING id
                ), refreshed AS (
                    SELECT %3$s(ARRAY(SELECT id FROM batch)) AS written
                )
                SELECT (SELECT count(*) FROM batch) FROM refreshed
                SQL,
            $changes,
            $limit === null ? '' : sprintf(' WHERE id IN (SELECT id FROM %s ORDER BY id LIMIT :limit FOR UPDATE SKIP LOCKED)', $changes),
            $this->names->shadowRefreshFunction($index),
        );

        return Coerce::int($c->fetchValue($sql, $limit === null ? [] : ['limit' => $limit]));
    }

    private function start(IndexDefinition $index): void
    {
        if (SharedWatch::applies($index)) {
            // a TRUNCATE the shared trigger logged before this run is a queue row (the job) only after a drain: drain first, so that the
            // job is older than the run, which then completes it (a TRUNCATE during the run is drained later: its job stays)
            try {
                $this->connection->fetchValue(sprintf('SELECT %s()', $this->names->drainFunction($index)));
            } catch (\Throwable) {
                // the run rebuilds every document anyway; the entries stay logged for the worker
            }
        }
        $this->started[$index->name] = Coerce::str($this->connection->fetchValue('SELECT clock_timestamp()::text'));
    }

    /** Only after a start this process noted: a resumed run completes nothing (its rebuild may predate the TRUNCATE). */
    private function completeRequest(Connection $c, IndexDefinition $index): void
    {
        if (isset($this->started[$index->name])) {
            $c->execute($this->schema->completeRebuildRequest($index, $this->started[$index->name]));
        }
    }

    private function unlock(IndexDefinition $index): void
    {
        $this->connection->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:key, 0))', ['key' => $this->names->rebuildLockKey($index)]);
    }
}
