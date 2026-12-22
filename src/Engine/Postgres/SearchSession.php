<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Query\Ast\Node;
use Fuzzphony\Core\Query\Filter\Condition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Sql\FuzzyQueryCompiler;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal The connection of the searches of one engine and the pg_trgm settings they need.
 *
 * Runs the statements of a search in ONE transaction when this engine may own it (inTransaction()), instead of one transaction
 * per statement that sets a setting (BEGIN, the setting, the statement, COMMIT: four round trips for one SELECT). Each statement
 * still sets what it needs (settle()), so none sees another's value, and the settings are transaction-local, so COMMIT leaves the
 * session as it was. When the caller has a transaction open, the settings are tracked the same way and the statements of the search
 * share ONE savepoint (opened at the first setting): the previous values are put back once at the end, and a search that fails after
 * it made a setting rolls back to the savepoint, so it leaves the caller's transaction usable, on PDO and on DBAL alike (the
 * savepoint is plain SQL, not the adapter's). A statement that fails before any setting aborts the caller's transaction, as any
 * failing statement of the application does. A connection that cannot say whether a transaction is open keeps the per-statement
 * path: each statement sets its own setting and puts the previous value back.
 */
final class SearchSession
{
    public const string WORD_SIMILARITY = 'pg_trgm.word_similarity_threshold';
    public const string SIMILARITY = 'pg_trgm.similarity_threshold';

    /**
     * Set while this session itself holds the transaction of a search (see inTransaction()): the pg_trgm settings it has set
     * in it, by name, with the value the session had before (original) and the one in force now (current). Null outside one.
     *
     * @var array<string, array{original: string|null, current: string|null}>|null
     */
    private ?array $settings = null;

    /** Whether the caller's transaction holds the search (settings are put back at the end, under a savepoint). */
    private bool $callerHeld = false;

    /** Whether the search's savepoint in the caller's transaction is open (it opens at the first setting). */
    private bool $savepoint = false;

    private const string SAVEPOINT = 'fuzzphony_search';

    public function __construct(
        private readonly Connection $connection,
        private readonly EngineGuard $guard,
    ) {}

    /** Whether this session holds the transaction of a search right now. */
    public function ownsTransaction(): bool
    {
        return $this->settings !== null && !$this->callerHeld;
    }

    /**
     * Whether the caller may have a transaction open (or the connection cannot say): a setting made inside it must be put back, and
     * a catalog answer is not to be trusted to stay true.
     */
    public function callerMayHoldTransaction(): bool
    {
        return $this->connection->inTransaction();
    }

    /**
     * Runs $work, the statements of one search, in ONE transaction when this session may own it (see the class comment).
     *
     * A statement that fails ends the search with its EngineFailure and rolls the transaction back, as it did when the
     * transaction was its own; no statement of a search is allowed to fail and be ignored, so nothing is left to poison.
     * A failing BEGIN or COMMIT is an EngineFailure of the search too.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function inTransaction(\Closure $work): mixed
    {
        if ($this->settings !== null) {
            return $work();
        }
        if ($this->connection->inTransaction()) {
            return $this->inCallersTransaction($work);
        }
        $state = new \stdClass();
        $state->entered = false;
        $state->thrown = null;
        try {
            return $this->connection->transactional(function () use ($work, $state): mixed {
                $state->entered = true;
                $this->settings = [];
                try {
                    return $work();
                } catch (\Throwable $e) {
                    $state->thrown = $e;

                    throw $e;
                } finally {
                    $this->settings = null;
                }
            });
        } catch (FuzzphonyException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($state->entered === true && $e === $state->thrown) {
                throw $e; // not the database's: it passes as it would without a transaction
            }
            // BEGIN, COMMIT or ROLLBACK failed
            $this->guard->metrics()->increment('fuzzphony.search.errors');

            throw EngineFailure::wrap('search', $e, Hints::INDEX);
        }
    }

    /**
     * The statements of a search inside the caller's transaction: the settings are tracked as in a transaction of our own, under one
     * savepoint that opens at the first of them (settle()); at the end the previous values are put back once and the savepoint released,
     * on failure the savepoint is rolled back (the settings with it) and the original exception passes.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function inCallersTransaction(\Closure $work): mixed
    {
        $this->settings = [];
        $this->callerHeld = true;
        try {
            $result = $work();
            if ($this->savepoint) {
                try {
                    $this->putBackAndRelease();
                } catch (\Throwable $e) {
                    $this->guard->metrics()->increment('fuzzphony.search.errors');

                    throw EngineFailure::wrap('search', $e, Hints::INDEX);
                }
            }

            return $result;
        } catch (\Throwable $e) {
            if ($this->savepoint) {
                try {
                    $this->connection->execute('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                    $this->connection->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);
                } catch (\Throwable) {
                    // the transaction is gone or aborted for another reason: the search's own failure is the one to report
                }
            }

            throw $e;
        } finally {
            $this->settings = null;
            $this->callerHeld = false;
            $this->savepoint = false;
        }
    }

    /** Puts the settings this search changed back to what the caller's transaction had, in one round trip, and releases the savepoint. */
    private function putBackAndRelease(): void
    {
        $sql = [];
        $params = [];
        foreach ($this->settings ?? [] as $name => $setting) {
            if ($setting['current'] !== $setting['original']) {
                $sql[] = sprintf("set_config('%s', :v%d, true)", $name, count($params));
                $params['v' . count($params)] = $setting['original'];
            }
        }
        if ($sql !== []) {
            $this->connection->fetchValue('SELECT ' . implode(', ', $sql), $params);
        }
        $this->connection->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);
        $this->savepoint = false;
    }

    /**
     * One statement of a search, at the word similarity it needs (null: it needs none).
     *
     * @return list<array<string, mixed>>
     */
    public function run(Statement $statement, ?float $wordSimilarity): array
    {
        return $this->guard->run('search', fn(): array => $this->fetch($statement->sql, $statement->params, $wordSimilarity, self::WORD_SIMILARITY, $statement->readsWordThreshold), Hints::INDEX);
    }

    /**
     * A candidate probe, which is not a Statement of the search: it holds a `<%` and sets its own similarity.
     *
     * @param array<string, scalar|null> $params
     *
     * @return list<array<string, mixed>>
     */
    public function runProbe(string $sql, array $params, float $wordSimilarity): array
    {
        return $this->guard->run('search', fn(): array => $this->fetch($sql, $params, $wordSimilarity, self::WORD_SIMILARITY, true), Hints::INDEX);
    }

    /**
     * The documents each typo-tolerant word matches on its own, asked word by word at the word's own similarity
     * (FuzzyQueryCompiler::probes(), $above as there): with the session's threshold set for the lowest word of the whole
     * statement, the trigram index would return (and PostgreSQL read) every row that merely starts alike for a word that needs
     * more. A word with more matches than $cap is left out and keeps its trigram condition.
     *
     * Each probe applies $conditions (tenant and filters): only documents the statement could return are probed.
     *
     * @param list<string>    $emptyQueries
     * @param list<Condition> $conditions
     *
     * @return array<string, list<int|string>> by candidate key
     */
    public function candidates(FuzzyQueryCompiler $fuzzy, Node $root, int $cap, array $emptyQueries, array $conditions, ?float $above = null): array
    {
        $probes = $fuzzy->probes($root, $cap, $emptyQueries, $conditions, $above, true);
        // Probed from the highest similarity to the lowest (words of equal similarity in query order: usort is stable): the pg_trgm setting changes only
        // when the value does, and the ranked statement that follows runs at the lowest of them, which is where the probes end.
        // Words of one similarity are asked in one statement (a UNION ALL of their probes, each with its own LIMIT and its own plan).
        $order = array_keys($probes);
        usort($order, static fn(string|int $x, string|int $y): int => $probes[$y]['similarity'] <=> $probes[$x]['similarity']);
        $groups = [];
        foreach ($order as $key) {
            $groups[(string) $probes[$key]['similarity']][] = $key;
        }
        $found = [];
        foreach ($groups as $keys) {
            $params = [];
            $statements = [];
            foreach ($keys as $key) {
                $statements[] = $probes[$key]['sql'];
                $params += $probes[$key]['params'];
            }
            $rows = $this->runProbe(count($keys) === 1 ? $statements[0] : Sql::taggedUnion($statements), $params, $probes[$keys[0]]['similarity']);
            $ids = array_fill_keys(array_keys($keys), []);
            foreach ($rows as $row) {
                $ids[count($keys) === 1 ? 0 : Coerce::int($row['k'])][] = is_int($row['id']) ? $row['id'] : Coerce::str($row['id']);
            }
            foreach ($keys as $n => $key) {
                sort($ids[$n]); // the probe has no order: the ids are bound into statements (explain() shows them), which must not follow the heap
                if (count($ids[$n]) <= $cap) {
                    $found[$key] = $ids[$n];
                }
            }
        }
        $candidates = [];
        foreach (array_keys($probes) as $key) { // as the query has them: the statement that binds the ids lists them in this order
            if (isset($found[$key])) {
                $candidates[$key] = $found[$key];
            }
        }

        return $candidates;
    }

    /**
     * One statement, with the pg_trgm setting $name at $value (null: it needs none).
     *
     * Inside the search transaction the setting is made there; otherwise a statement with a setting is wrapped in a transaction of its
     * own (and joins the caller's, putting the previous value back).
     *
     * @param array<string, scalar|null> $params
     * @param bool                       $readsWordThreshold whether the statement compares words with `<%` (the only operator that reads
     *                                                       pg_trgm.word_similarity_threshold), declared by its Statement
     *
     * @return list<array<string, mixed>>
     */
    public function fetch(string $sql, array $params, ?float $value, string $name, bool $readsWordThreshold = false): array
    {
        if ($this->settings !== null) {
            $this->settle($value, $name, $readsWordThreshold);

            return $this->connection->fetchAll($sql, $params);
        }
        if ($value === null) {
            // nothing to set, so nothing to scope to a transaction: a single SELECT needs no BEGIN and COMMIT (two round trips)
            return $this->connection->fetchAll($sql, $params);
        }

        // Computed before transactional() opens (or joins) a transaction, so it reflects whether
        // the *caller* already had one open, not the one this call is about to start itself.
        $restore = $this->callerMayHoldTransaction();

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->transactional(
            static fn(Connection $c) => self::withSimilarityThreshold($c, $value, $restore, static fn() => $c->fetchAll($sql, $params), $name),
        );

        return $rows;
    }

    /**
     * The rows of EXPLAIN [ANALYZE] of a statement, at the word similarity it ran with.
     *
     * @return list<string>
     */
    public function plan(Statement $statement, ?float $wordSimilarity, bool $analyze): array
    {
        $restore = $this->callerMayHoldTransaction();

        /** @var list<string> $plan */
        $plan = $this->connection->transactional(fn(Connection $c) => self::withSimilarityThreshold(
            $c,
            $wordSimilarity,
            $restore,
            static function () use ($c, $statement, $analyze) {
                $rows = $c->fetchAll(($analyze ? 'EXPLAIN (ANALYZE, BUFFERS) ' : 'EXPLAIN ') . $statement->sql, $statement->params);

                return array_map(static fn(array $row): string => Coerce::str(reset($row)), $rows);
            },
        ));

        return $plan;
    }

    /**
     * Inside the search transaction: makes the setting what the next statement needs, and nothing more.
     *
     * A value that is already in force is not set again (a transaction keeps it until it ends). The first time a setting is
     * set, the value the session had is read in the same round trip, as withSimilarityThreshold() reads it. A statement that
     * sets nothing must see the session's own value, as it did outside a transaction: the one that declares it reads the word
     * similarity (`<%`) gets it back when this transaction has changed it; the others (the strict full-text statements, the
     * facets over strict candidates) do not read the setting and cost no round trip.
     */
    private function settle(?float $value, string $name, bool $readsWordThreshold): void
    {
        $setting = $this->settings[$name] ?? null;
        if ($value === null) {
            if ($setting !== null && $setting['current'] !== $setting['original'] && $name === self::WORD_SIMILARITY && $readsWordThreshold) {
                self::put($this->connection, $name, $setting['original']);
                $this->settings[$name]['current'] = $setting['original'];
            }

            return;
        }
        if ($this->callerHeld && !$this->savepoint) {
            $this->connection->execute('SAVEPOINT ' . self::SAVEPOINT);
            $this->savepoint = true;
        }
        $text = (string) $value;
        if ($setting === null) {
            $previous = self::readAndSet($this->connection, $name, $text);
            $this->settings[$name] = ['original' => is_string($previous) ? $previous : null, 'current' => $text];
        } elseif ($setting['current'] !== $text) {
            self::put($this->connection, $name, $text);
            $this->settings[$name]['current'] = $text;
        }
    }

    /**
     * Runs $work with pg_trgm.word_similarity_threshold set, which lets "<%" use the trigram
     * index, and puts the previous value back afterwards. The setting is transaction-local, but
     * when the caller already has a transaction open (or a savepoint is released) it would
     * otherwise stay on until the caller commits. A search leaves no session state behind.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private static function withSimilarityThreshold(Connection $c, ?float $similarityThreshold, bool $restore, \Closure $work, string $name = self::WORD_SIMILARITY): mixed
    {
        if ($similarityThreshold === null) {
            return $work();
        }
        $previous = self::readAndSet($c, $name, (string) $similarityThreshold);
        $result = $work();
        if ($restore) {
            self::put($c, $name, is_string($previous) ? $previous : null);
        }

        return $result;
    }

    /**
     * Sets the transaction-local setting and returns the value it had; the previous value is read before the new one is set (the
     * CTE is evaluated first). NULL (the extension is not loaded yet) is restored as the default.
     */
    private static function readAndSet(Connection $c, string $name, string $text): mixed
    {
        return $c->fetchValue(
            sprintf("WITH old AS MATERIALIZED (SELECT current_setting('%1\$s', true) AS v) SELECT v, set_config('%1\$s', :t, true) FROM old", $name),
            ['t' => $text],
        );
    }

    private static function put(Connection $c, string $name, ?string $value): void
    {
        $c->fetchValue(sprintf("SELECT set_config('%s', :v, true)", $name), ['v' => $value]);
    }
}
