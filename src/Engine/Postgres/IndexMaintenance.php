<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\IndexSource;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\Schema\SharedWatch;
use Fuzzphony\Engine\Postgres\Schema\Types;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use Fuzzphony\Engine\Postgres\Sql\KeySql;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal Keeping the index current: refreshing documents, listing the source's ids, pruning orphans, the work queue and the
 * records of a (shadow) rebuild. Every statement is guarded with the remedy for the failure it most likely meets.
 */
final readonly class IndexMaintenance
{
    public function __construct(
        private Connection $connection,
        private Names $names,
        private PostgresSchemaGenerator $schema,
        private ShadowRebuild $rebuild,
        private EngineGuard $guard,
    ) {}

    /**
     * @param list<int|string|array<array-key, mixed>> $ids a composite id is its key text or an array of every part (any non-canonical spelling resolves to the canonical key)
     *
     * @throws InvalidArgument a composite key of the wrong arity, with a missing, unknown, NULL or mistyped part, or an array for a single-column id
     */
    public function refresh(IndexDefinition $index, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $ids = self::canonicalIds($index, $ids);

        return $this->guard->run('refresh', fn(): int => $this->dataAware($ids, fn(): int => Coerce::int($this->connection->fetchValue(
            sprintf('SELECT %s(CAST(:ids AS %s[]))', $this->names->refreshFunction($index), Types::id($index->idType)),
            ['ids' => Sql::arrayLiteral(array_values($ids))],
        ))), 'Run "fuzzphony:schema --apply" to create the refresh function, then "fuzzphony:doctor".');
    }

    /**
     * A failure on the data of a source row (a cast, a constraint, a value too big) is not a missing schema: it names the batch of ids that
     * holds the row (ids, never the row's values: the driver's message can carry them) and the way on, instead of "run schema --apply".
     *
     * @template T
     *
     * @param list<int|string>|array<array-key, mixed> $ids
     * @param \Closure(): T                            $operation
     *
     * @return T
     */
    private function dataAware(array $ids, \Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (\Throwable $e) {
            if (!$e instanceof FuzzphonyException && ErrorSummary::isDataError($e) && $ids !== []) {
                $first = array_values($ids)[0];
                $last = $ids[array_key_last($ids)];
                $show = static fn(mixed $id): string => is_scalar($id) ? (string) $id : 'a composite key';

                throw EngineFailure::wrap('refresh', $e, sprintf(
                    'A source row of the batch of %d id(s) from %s to %s cannot be turned into a document (a data problem, not the schema): fix that row or the cast, then run the reindex again (--from=<the last id it printed> continues a full run).',
                    count($ids),
                    $show($first),
                    $show($last),
                ));
            }

            throw $e;
        }
    }

    /**
     * The ids a caller passed as the ones the refresh function takes: a composite key (text or array of parts) in its canonical text, once.
     *
     * @param list<int|string|array<array-key, mixed>> $ids
     *
     * @return list<int|string>
     */
    private static function canonicalIds(IndexDefinition $index, array $ids): array
    {
        if ($index->isMultiSource()) {
            return self::canonicalSourceKeys($index, $ids);
        }
        $key = $index->compositeKey();
        $out = [];
        foreach ($ids as $id) {
            if (is_array($id) && $key === null) {
                throw new InvalidArgument(sprintf('Index "%s" has a single-column id: pass an int or a string, not an array of parts.', $index->name));
            }
            $out[] = $key === null ? $id : $key->canonical(is_int($id) ? (string) $id : $id);
        }

        return $key === null ? $out : array_values(array_unique($out));
    }

    /**
     * The stored keys of a multi-source index as the refresh function takes them: `<kind>:<key>`, a composite source's key in its
     * canonical text (an unknown kind or a single-column source's id is passed on as it is: it matches no document).
     *
     * @param list<int|string|array<array-key, mixed>> $ids
     *
     * @return list<int|string>
     */
    private static function canonicalSourceKeys(IndexDefinition $index, array $ids): array
    {
        $composite = array_any($index->sources, static fn(IndexSource $s): bool => $s->source->key !== null);
        $out = [];
        foreach ($ids as $id) {
            if (is_array($id)) {
                throw new InvalidArgument(sprintf('Index "%s" has several sources: pass each key as "<source>:<id>" (a composite id: "<source>:10|2"), not an array of parts.', $index->name));
            }
            [$kind, $raw] = explode(':', (string) $id, 2) + ['', ''];
            $source = $index->sourceNamed($kind);
            $key = $source?->source->key;
            if ($source !== null && $key === null && !self::castable($raw, $source->idType)) {
                // the refresh function casts the id to the source's type: PostgreSQL would fail the whole batch on it
                throw new InvalidArgument(sprintf('Index "%s": a key of source "%s" is "%s:<id>" with %s id; the id given is not one.', $index->name, $kind, $kind, match ($source->idType) {
                    IdType::Int => 'an integer',
                    IdType::Uuid => 'a UUID',
                    IdType::String => 'a string (valid UTF-8 without NUL bytes)',
                }));
            }
            $out[] = $key === null ? $id : $kind . ':' . $key->canonical($raw);
        }

        return $composite ? array_values(array_unique($out)) : $out;
    }

    /**
     * Whether PostgreSQL takes the text as an id of the type (what the refresh function's `::bigint` / `::uuid` cast accepts, so a
     * spelling it took before, `007` or an upper-case UUID, still passes): an integer in the bigint range with an optional sign,
     * leading zeros and surrounding white space; a UUID of 32 hex digits, a hyphen allowed after any group of four, in braces or
     * not; a string that is valid UTF-8 without NUL bytes.
     */
    private static function castable(string $raw, IdType $type): bool
    {
        return match ($type) {
            IdType::Int => preg_match('/^([+-]?)0*(\d{1,19})$/D', trim($raw, " \t\n\r\v\f"), $m) === 1 && is_int(filter_var($m[1] . $m[2], FILTER_VALIDATE_INT)),
            IdType::Uuid => preg_match('/^(\{[0-9a-f]{4}(-?[0-9a-f]{4}){7}\}|[0-9a-f]{4}(-?[0-9a-f]{4}){7})$/Di', $raw) === 1,
            IdType::String => preg_match('//u', $raw) === 1 && !str_contains($raw, "\0"),
        };
    }

    /** @return list<int|string> */
    public function sourceIds(IndexDefinition $index, int|string|null $after, int $limit): array
    {
        if ($index->isMultiSource()) {
            return $this->multiSourceIds($index, $after === null ? null : (string) $after, $limit);
        }
        $key = $index->compositeKey();
        if ($key !== null) {
            return $this->compositeSourceIds($index, $key, $after === null ? null : (string) $after, $limit);
        }
        $params = ['limit' => $limit];
        $where = '';
        if ($after !== null) {
            $where = sprintf('WHERE doc.fz_id > CAST(:after AS %s)', Types::id($index->idType));
            $params['after'] = (string) $after;
        }
        $rows = $this->guard->run('source ids', fn(): array => $this->connection->fetchAll(sprintf(
            'SELECT doc.fz_id::text AS id FROM (%s) AS doc %s ORDER BY doc.fz_id LIMIT :limit',
            DocumentSql::select($index),
            $where,
        ), $params), 'Run "bin/console fuzzphony:doctor": it checks that the source can be queried.');

        return array_map(static fn(array $row): int|string => $index->idType->cast(Coerce::str($row['id'])), $rows);
    }

    /**
     * The keys of a composite id, paged by the tuple of the part columns (the source key's own order: an index range scan); a row
     * with a NULL part is not a document. `$after` is the last key of the previous batch.
     *
     * @return list<string>
     */
    private function compositeSourceIds(IndexDefinition $index, CompositeKey $key, ?string $after, int $limit): array
    {
        $columns = KeySql::columns($key);
        $where = array_map(static fn(string $c): string => $c . ' IS NOT NULL', $columns);
        $params = ['limit' => $limit];
        if ($after !== null) {
            $cursor = [];
            $values = array_values($key->parts($after));
            foreach (array_values($key->parts) as $i => $type) {
                $cursor[] = sprintf('CAST(:p%d AS %s)', $i, Types::id($type));
                $params['p' . $i] = (string) $values[$i];
            }
            $where[] = sprintf('(%s) > (%s)', implode(', ', $columns), implode(', ', $cursor));
        }
        $rows = $this->guard->run('source ids', fn(): array => $this->connection->fetchAll(sprintf(
            'SELECT %s AS id FROM (%s) AS d WHERE %s ORDER BY %s LIMIT :limit',
            KeySql::documentId($key),
            DocumentSql::raw($index),
            implode(' AND ', $where),
            implode(', ', $columns),
        ), $params), 'Run "bin/console fuzzphony:doctor": it checks that the source can be queried.');

        return array_map(static fn(array $row): string => Coerce::str($row['id']), $rows);
    }

    /**
     * The stored keys of a multi-source index, source by source (in declaration order) and by the source's own key inside it, so a
     * batch reads one source's index in order instead of sorting the union. `$after` is the last key of the previous batch.
     *
     * @return list<string>
     */
    private function multiSourceIds(IndexDefinition $index, ?string $after, int $limit): array
    {
        $sources = $index->activeSources();
        $from = 0;
        $afterId = null;
        if ($after !== null) {
            $kind = explode(':', $after, 2)[0];
            foreach ($sources as $i => $source) {
                if ($source->name === $kind) {
                    $from = $i;
                    $afterId = substr($after, strlen($kind) + 1);
                }
            }
        }
        $keys = [];
        foreach (array_slice($sources, $from) as $i => $source) {
            if ($source->source->key !== null) {
                // a composite source: paged by the tuple of its part columns, like a single-source composite index
                foreach ($this->compositeSourceIds($index->forSource($source), $source->source->key, $i === 0 ? $afterId : null, $limit - count($keys)) as $id) {
                    $keys[] = $source->key($id);
                }
                if (count($keys) >= $limit) {
                    break;
                }
                continue;
            }
            $params = ['limit' => $limit - count($keys)];
            $where = '';
            if ($i === 0 && $afterId !== null) {
                $where = sprintf('WHERE d.%s > CAST(:after AS %s)', Sql::ident($source->source->idColumn), Types::id($source->idType));
                $params['after'] = $afterId;
            }
            $rows = $this->guard->run('source ids', fn(): array => $this->connection->fetchAll(sprintf(
                'SELECT d.%1$s::text AS id FROM (%2$s) AS d %3$s ORDER BY d.%1$s LIMIT :limit',
                Sql::ident($source->source->idColumn),
                $source->source->query ?? 'SELECT * FROM ' . Sql::ident((string) $source->source->table),
                $where,
            ), $params), 'Run "bin/console fuzzphony:doctor": it checks that the source can be queried.');
            foreach ($rows as $row) {
                $keys[] = $source->key(Coerce::str($row['id']));
            }
            if (count($keys) >= $limit) {
                break;
            }
        }

        return $keys;
    }

    public function pruneOrphans(IndexDefinition $index, int $batchSize): int
    {
        if ($batchSize < 1) {
            throw new InvalidArgument('Batch size must be >= 1.');
        }
        // Keyset pagination over the sidecar: each statement checks (and locks) at most one batch,
        // and the whole run reads every indexed id once. Same anti-join as the refresh function.
        $sidecar = $this->names->sidecar($index);
        // multi-source: the documents of the batch only are looked up (each kind's part in its own source); a narrowed run touches one kind
        $multi = $index->isMultiSource();
        $kind = $multi ? $index->onlySource : null;
        $idType = $multi ? 'text' : Types::id($index->idType);
        $documents = $multi || $index->hasCompositeKey() ? DocumentSql::select($index, '(SELECT array_agg(x.id) FROM batch AS x)') : DocumentSql::select($index);
        $sql = static fn(bool $first): string => sprintf(
            <<<'SQL'
                WITH batch AS (
                    SELECT s.id FROM %1$s AS s %2$s ORDER BY s.id LIMIT :limit
                ), removed AS (
                    DELETE FROM %1$s AS s
                    USING batch AS b
                    WHERE s.id = b.id
                      AND NOT EXISTS (SELECT 1 FROM (%3$s) AS doc WHERE %4$sdoc.fz_id = b.id)
                    RETURNING 1
                )
                SELECT (SELECT count(*) FROM batch) AS scanned,
                       (SELECT b.id::text FROM batch AS b ORDER BY b.id DESC LIMIT 1) AS last,
                       (SELECT count(*) FROM removed) AS removed
                SQL,
            $sidecar,
            self::where($first ? null : 's.id > CAST(:after AS ' . $idType . ')', $kind === null ? null : 's.kind = ' . Sql::string($kind)),
            $documents,
            // see PostgresSchemaGenerator::orphanDelete(): restricts a source that is not flattened (GROUP BY ...) to the batch
            $multi || $index->hasCompositeKey() ? '' : 'doc.fz_id = ANY(ARRAY(SELECT x.id FROM batch AS x)) AND ',
        );

        $removed = $this->pruneBatches($index, $sql, $batchSize);
        if (!$multi && $index->manyFields() !== []) {
            // the values rows of the documents just removed (and of any that lost theirs some other way)
            $this->guard->run('orphan pruning', fn(): int => $this->connection->execute(sprintf(
                'DELETE FROM %1$s AS v WHERE NOT EXISTS (SELECT 1 FROM %2$s AS s WHERE s.id = v.doc)',
                $this->names->values($index),
                $sidecar,
            )), Hints::SCHEMA_AND_DOCTOR);
        }

        return $removed;
    }

    /** @param \Closure(bool): string $sql the batch statement ($first: no keyset condition yet) */
    private function pruneBatches(IndexDefinition $index, \Closure $sql, int $batchSize): int
    {
        return $this->guard->run('orphan pruning', function () use ($index, $sql, $batchSize): int {
            $removed = 0;
            $after = null;
            do {
                $params = ['limit' => $batchSize];
                if ($after !== null) {
                    $params['after'] = $after;
                }
                $row = $this->connection->fetchAll($sql($after === null), $params)[0];
                $removed += Coerce::int($row['removed']);
                $after = $row['last'] === null ? null : Coerce::str($row['last']);
            } while ($after !== null && Coerce::int($row['scanned']) === $batchSize);
            // the end of a full in-place run
            $this->rebuild->complete($index);

            return $removed;
        }, Hints::SCHEMA_AND_DOCTOR);
    }

    private static function where(?string ...$conditions): string
    {
        $conditions = array_filter($conditions, static fn(?string $c): bool => $c !== null);

        return $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
    }

    public function recordReindex(IndexDefinition $index): void
    {
        // a missing table is a no-op (the statement checks), so a failure is almost always a missing privilege
        $this->guard->run(
            'reindex record',
            fn(): int => $this->connection->execute($this->schema->reindexed($index)),
            sprintf('The role running the reindex needs SELECT and UPDATE on %s.', $this->names->meta()),
        );
    }

    /**
     * The condition under which a queued item is taken: one that failed waits for its back-off (60 s, doubling to an hour per
     * failure in a row). Unqualified columns, so it fits the batch statement and the claim of the split alike.
     */
    private const string DUE = "(failed_at IS NULL OR failed_at + least(3600, 60 * power(2, least(attempts, 10) - 1)) * interval '1 second' <= clock_timestamp())";

    /**
     * Moves what the shared trigger logged for the index into its queue (queue sync, statement-level triggers); a no-op for the
     * other modes. Several workers may call it at once.
     */
    public function drainChanges(IndexDefinition $index): int
    {
        if (!SharedWatch::applies($index)) {
            return 0;
        }

        return $this->guard->run('queue processing', function () use ($index): int {
            $moved = 0;
            // each call moves a bounded stretch of the log; the next one starts where it ended (an empty log costs one read-only probe)
            for ($round = 0; $round < self::DRAIN_ROUNDS && $this->logHasEntries($index); ++$round) {
                $moved += Coerce::int($this->connection->fetchValue(sprintf('SELECT %s()', $this->names->drainFunction($index))));
            }

            return $moved;
        }, Hints::SCHEMA_AND_DOCTOR);
    }

    /** A drain call per cycle is bounded: a backlog of many stretches is finished by the following calls. */
    private const int DRAIN_ROUNDS = 25;

    /**
     * Whether the shared log holds an entry past the index's cursor, or the index was restored from another cluster (a read-only
     * probe: no lock, no transaction id).
     */
    private function logHasEntries(IndexDefinition $index): bool
    {
        return (bool) $this->connection->fetchValue(
            sprintf(
                'SELECT EXISTS (SELECT 1 FROM %1$s AS w JOIN %2$s AS l ON l.tbl = w.tbl AND l.xid >= w.cur_xid AND l.xid < pg_snapshot_xmin(pg_current_snapshot())::text::bigint WHERE w.index_name = :index) OR EXISTS (SELECT 1 FROM %1$s AS w WHERE w.index_name = :index AND %3$s)',
                $this->names->watches(),
                $this->names->watchLog(),
                SharedWatch::RESTORED,
            ),
            ['index' => $index->name],
        );
    }

    public function processQueue(IndexDefinition $index, int $limit): int
    {
        $this->drainChanges($index);
        // Taking the batch and refreshing it happen in ONE statement and transaction:
        // if the refresh fails, the ids stay in the queue. SKIP LOCKED lets workers run in parallel.
        $sql = sprintf(
            <<<'SQL'
                WITH batch AS (
                    DELETE FROM %1$s
                    WHERE (index_name, doc_id) IN (
                        SELECT index_name, doc_id FROM %1$s
                        WHERE index_name = :index AND %5$s AND %4$s
                        ORDER BY queued_at
                        LIMIT :limit
                        FOR UPDATE SKIP LOCKED
                    )
                    RETURNING doc_id
                ), refreshed AS (
                    SELECT %2$s(ARRAY(SELECT doc_id::%3$s FROM batch)) AS written
                )
                SELECT (SELECT count(*) FROM batch) FROM refreshed
                SQL,
            $this->names->queue(),
            $this->names->refreshFunction($index),
            Types::id($index->idType),
            self::DUE,
            self::notARequest($index),
        );

        return $this->guard->run(
            'queue processing',
            function () use ($index, $limit, $sql): int {
                try {
                    return Coerce::int($this->connection->transactional(
                        static fn(Connection $c): mixed => $c->fetchValue($sql, ['index' => $index->name, 'limit' => $limit]),
                    ));
                } catch (\Throwable $e) {
                    if (!ErrorSummary::isDataError($e)) {
                        throw $e;
                    }

                    // one document the refresh cannot build must not hold the others back
                    return $this->processSplit($index, $limit);
                }
            },
            Hints::SCHEMA_AND_DOCTOR,
        );
    }

    /**
     * A batch whose refresh failed on the data: takes it again, refreshes it in halves down to single ids and puts back only the
     * ids that fail on their own (with the error class and SQLSTATE, never the driver's message: it can carry the source row).
     * Those wait for a back-off before they are tried again.
     *
     * @return int the ids refreshed
     */
    private function processSplit(IndexDefinition $index, int $limit): int
    {
        return Coerce::int($this->connection->transactional(function (Connection $c) use ($index, $limit): int {
            // deleted first, like the batch: a drain that queues one of these documents again waits for this transaction, while a row that
            // is only locked counts as queued and would then be deleted together with the change it stands for
            $rows = $c->fetchAll(sprintf(
                <<<'SQL'
                    DELETE FROM %1$s
                    WHERE (index_name, doc_id) IN (SELECT index_name, doc_id FROM %1$s WHERE index_name = :index AND %2$s AND %3$s ORDER BY queued_at LIMIT :limit FOR UPDATE SKIP LOCKED)
                    RETURNING doc_id, queued_at, attempts
                    SQL,
                $this->names->queue(),
                self::notARequest($index),
                self::DUE,
            ), ['index' => $index->name, 'limit' => $limit]);
            $failed = [];
            $done = $this->refreshHalves($c, $index, array_map(static fn(array $row): string => Coerce::str($row['doc_id']), $rows), $failed);
            foreach ($rows as $row) {
                $error = $failed[Coerce::str($row['doc_id'])] ?? null;
                if ($error !== null) {
                    $c->execute(
                        sprintf('INSERT INTO %s (index_name, doc_id, queued_at, attempts, last_error, failed_at) VALUES (:index, :id, CAST(:queued AS timestamptz), :attempts, :error, clock_timestamp())', $this->names->queue()),
                        ['index' => $index->name, 'id' => Coerce::str($row['doc_id']), 'queued' => Coerce::str($row['queued_at']), 'attempts' => Coerce::int($row['attempts']) + 1, 'error' => $error],
                    );
                }
            }

            return count($done);
        }));
    }

    /**
     * @param list<string>          $ids
     * @param array<string, string> $failed the ids that fail on their own, with the error class and SQLSTATE
     *
     * @return list<string> the ids refreshed (inside the open transaction)
     */
    private function refreshHalves(Connection $c, IndexDefinition $index, array $ids, array &$failed): array
    {
        if ($ids === []) {
            return [];
        }
        $c->execute('SAVEPOINT fz_split');
        try {
            $c->fetchValue(
                sprintf('SELECT %s(CAST(:ids AS %s[]))', $this->names->refreshFunction($index), Types::id($index->idType)),
                ['ids' => Sql::arrayLiteral($ids)],
            );
            $c->execute('RELEASE SAVEPOINT fz_split');

            return $ids;
        } catch (\Throwable $e) {
            $c->execute('ROLLBACK TO SAVEPOINT fz_split');
            $c->execute('RELEASE SAVEPOINT fz_split');
            if (!ErrorSummary::isDataError($e)) {
                throw $e;
            }
            if (count($ids) === 1) {
                $failed[$ids[0]] = ErrorSummary::describe($e);

                return [];
            }
        }
        $half = intdiv(count($ids), 2);

        return [
            ...$this->refreshHalves($c, $index, array_slice($ids, 0, $half), $failed),
            ...$this->refreshHalves($c, $index, array_slice($ids, $half), $failed),
        ];
    }

    /** The items waiting: the queue plus what the shared trigger logged and the index has not drained yet. */
    public function queueSize(IndexDefinition $index): int
    {
        return $this->guard->run('queue size', fn(): int => Coerce::int($this->connection->fetchValue(
            sprintf('SELECT count(*) FROM %s WHERE index_name = :index', $this->names->queue()),
            ['index' => $index->name],
        )) + $this->pendingChanges($index), 'Run "fuzzphony:schema --apply" to create the queue table.');
    }

    /**
     * The gauges of `Engine::operationalStats()`: one statement each, on the small queue, watches and change-log tables (the queue by its
     * (index_name, queued_at) index, the log by the entries past the index's cursor). A statement that fails (a table or column of an
     * older schema) leaves its gauges out; the worker never stops over a metric.
     *
     * @return array<string, float>
     */
    public function operationalStats(IndexDefinition $index): array
    {
        $stats = [];
        try {
            $row = $this->connection->fetchAll(
                sprintf("SELECT count(*) FILTER (WHERE attempts > 0 AND doc_id <> '*') AS failing, coalesce(extract(epoch FROM now() - min(queued_at)), 0)::bigint AS oldest FROM %s WHERE index_name = :index", $this->names->queue()),
                ['index' => $index->name],
            )[0] ?? null;
            if ($row !== null) {
                $stats['fuzzphony.queue.failing_items'] = (float) Coerce::int($row['failing']);
                $stats['fuzzphony.queue.oldest_age_seconds'] = (float) Coerce::int($row['oldest']);
            }
        } catch (\Throwable) {
        }
        if (!SharedWatch::applies($index)) {
            return $stats;
        }
        try {
            $row = $this->connection->fetchAll(
                sprintf('SELECT count(l.tbl) AS entries, coalesce(extract(epoch FROM now() - min(l.at)), 0)::bigint AS oldest FROM %s AS w LEFT JOIN %s AS l ON l.tbl = w.tbl AND l.xid >= CASE WHEN %s THEN 0 ELSE w.cur_xid END WHERE w.index_name = :index', $this->names->watches(), $this->names->watchLog(), SharedWatch::RESTORED),
                ['index' => $index->name],
            )[0] ?? null;
            if ($row !== null) {
                $stats['fuzzphony.watch_log.entries'] = (float) Coerce::int($row['entries']);
                $stats['fuzzphony.watch_log.oldest_age_seconds'] = (float) Coerce::int($row['oldest']);
            }
        } catch (\Throwable) {
        }
        try {
            $stats['fuzzphony.watch.bad_rows'] = (float) Coerce::int($this->connection->fetchValue(
                sprintf('SELECT coalesce(sum(bad_rows), 0)::bigint FROM %s WHERE index_name = :index', $this->names->watches()),
                ['index' => $index->name],
            ));
        } catch (\Throwable) {
        }

        return $stats;
    }

    /** The entries of the shared log the index has not drained yet (they become queue rows at its next drain). */
    public function pendingChanges(IndexDefinition $index): int
    {
        if (!SharedWatch::applies($index)) {
            return 0;
        }

        return Coerce::int($this->connection->fetchValue(
            sprintf('SELECT count(*) FROM %s AS w JOIN %s AS l ON l.tbl = w.tbl AND l.xid >= CASE WHEN %s THEN 0 ELSE w.cur_xid END WHERE w.index_name = :index', $this->names->watches(), $this->names->watchLog(), SharedWatch::RESTORED),
            ['index' => $index->name],
        ));
    }

    /** The queue rows that are documents: not the rebuild requests (`*`, and for a multi-source index `*:<kind>`). */
    private static function notARequest(IndexDefinition $index): string
    {
        return $index->isMultiSource() ? "doc_id <> '*' AND NOT starts_with(doc_id, '*:')" : "doc_id <> '*'";
    }

    /**
     * The sources of a multi-source index a TRUNCATE asked a rebuild of (queue rows `*:<kind>`); empty for the other indexes, and
     * when the whole index is to be rebuilt (the `*` row, see rebuildRequested()).
     *
     * @return list<string>
     */
    public function rebuildRequestedSources(IndexDefinition $index): array
    {
        if (!$index->isMultiSource()) {
            return [];
        }
        try {
            $this->drainChanges($index);
        } catch (\Throwable) {
            // the queue as it is decides
        }
        $rows = $this->guard->run('queue processing', fn(): array => $this->connection->fetchAll(
            sprintf("SELECT substr(doc_id, 3) AS kind FROM %s WHERE index_name = :index AND starts_with(doc_id, '*:')", $this->names->queue()),
            ['index' => $index->name],
        ), Hints::SCHEMA_AND_DOCTOR);
        $requested = array_map(static fn(array $row): string => Coerce::str($row['kind']), $rows);

        return array_values(array_filter(array_map(static fn($source): string => $source->name, $index->sources), static fn(string $name): bool => in_array($name, $requested, true)));
    }

    public function rebuildRequested(IndexDefinition $index): bool
    {
        // a TRUNCATE the shared trigger logged is a queue row only after the drain (a drain that fails is reported by processQueue(), which drains again)
        try {
            $this->drainChanges($index);
        } catch (\Throwable) {
            // the queue as it is decides
        }

        return $this->guard->run('queue processing', fn(): bool => (bool) $this->connection->fetchValue(
            sprintf("SELECT EXISTS (SELECT 1 FROM %s WHERE index_name = :index AND doc_id = '*')", $this->names->queue()),
            ['index' => $index->name],
        ), Hints::SCHEMA_AND_DOCTOR);
    }

    public function recordRebuildFailure(IndexDefinition $index, string $message): void
    {
        $this->guard->run('rebuild failure record', fn(): int => $this->connection->execute(
            sprintf('UPDATE %s SET rebuild_failed_at = now(), rebuild_failures = coalesce(rebuild_failures, 0) + 1, rebuild_error = :message WHERE index_name = :index', $this->names->meta()),
            ['index' => $index->name, 'message' => $message],
        ), sprintf('Run "fuzzphony:schema --apply" (it adds the failure columns); the worker role needs SELECT and UPDATE on %s.', $this->names->meta()));
    }

    public function beginRebuild(IndexDefinition $index, bool $resume, int|string|null $resumeAfter = null): bool
    {
        return $this->guard->run('rebuild', fn(): bool => $this->rebuild->begin($index, $resume, $resumeAfter), Hints::REBUILD);
    }

    /** @param list<int|string> $ids */
    public function refreshShadow(IndexDefinition $index, array $ids): int
    {
        return $this->guard->run('rebuild', fn(): int => $this->dataAware($ids, fn(): int => $this->rebuild->refresh($index, $ids)), Hints::REBUILD);
    }

    public function finishRebuild(IndexDefinition $index): void
    {
        $this->guard->run('rebuild', function () use ($index): null {
            $this->rebuild->finish($index);

            return null;
        }, Hints::REBUILD);
    }

    public function abortRebuild(IndexDefinition $index, bool $keepShadow): void
    {
        $this->guard->run('rebuild', function () use ($index, $keepShadow): null {
            $this->rebuild->abort($index, $keepShadow);

            return null;
        }, Hints::REBUILD);
    }

    public function discardLeftoverRebuild(IndexDefinition $index): bool
    {
        return $this->guard->run('rebuild', fn(): bool => $this->rebuild->discardLeftover($index), Hints::REBUILD);
    }
}
