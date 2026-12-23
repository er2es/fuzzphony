<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\Watch;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Schema\SchemaPlan;
use Fuzzphony\Core\Schema\Statement;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\ReindexOptions;
use Fuzzphony\Engine\Postgres\Freshness;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\Inspection\ServerVersion;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\Ident;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal Creates and fills the automatic indexes that are missing or outdated, and removes those whose controller is gone. What is
 * ready is not touched, so it can run after every deployment.
 */
final readonly class AdminIndexSetup
{
    /** In a line of run(): this index could not be prepared. */
    public const string FAILED = 'failed: ';

    public function __construct(
        private AdminIndexes $indexes,
        private Fuzzphony $fuzzphony,
        private Connection $connection,
        private Names $names,
        private IndexFreshness $freshness,
        /** Seconds between two signs of life while a large index is filled. */
        private int $silence = 10,
    ) {}

    /**
     * @param int|null                      $rows   index at most this many rows in this run and leave larger tables to the command; null = everything
     * @param (\Closure(string): void)|null $report a line as soon as something is done, and now and then while a large index is filled
     * @param bool                          $remove remove the indexes no list uses any more; false = say so
     *
     * @return list<string> what was done, a line per index; empty when everything was ready
     */
    public function run(?int $rows = null, ?\Closure $report = null, bool $remove = true): array
    {
        $problem = ServerVersion::problem($this->connection);
        if ($problem !== null) {
            $line = self::FAILED . $problem . '. EasyAdmin\'s own search goes on answering';
            $report?->__invoke($line);

            return [$line];
        }

        $done = $this->alone(function () use ($rows, $report, $remove): array {
            $done = [];
            foreach ($this->indexes->definitions() as $index) {
                try {
                    $line = $this->prepare($index, $rows, $report);
                } catch (\Throwable $e) {
                    $line = sprintf('%s: %s%s', $index->name, self::FAILED, $e->getMessage()); // the others still get theirs
                }
                if ($line !== null) {
                    $done[] = $line;
                    $report?->__invoke($line);
                }
            }
            foreach ($this->orphans($remove) as $line) {
                $done[] = $line;
                $report?->__invoke($line);
            }

            return $done;
        });
        if ($done === null) {
            $done = ['another process is making the indexes at this moment'];
            $report?->__invoke($done[0]);
        }

        return $done;
    }

    /** One index, when its table has at most this many rows: a developer opens a list whose controller has just been written. */
    public function small(IndexDefinition $index, int $rows): bool
    {
        return $this->alone(function () use ($index, $rows): bool {
            $this->prepare($index, $rows);

            return $this->freshness->state($index) === Freshness::Current;
        }) === true;
    }

    /** @param int|null $rows how many rows may still be indexed; less by those of this index afterwards */
    private function prepare(IndexDefinition $index, ?int &$rows, ?\Closure $report = null): ?string
    {
        // not state(): changes that wait would hide that the index has lost its rows; without a limit all of them, whatever an import has left
        $state = $this->freshness->catchUp($index, ...($rows === null ? [\INF] : []));
        $missing = $state === Freshness::NotApplied || $state === Freshness::NotFilled;
        if (!$missing) {
            $this->connection->execute($this->letWritersLog($index)->sql); // a database user added since: also when the table is too large for the rest
        }
        if ($rows !== null) {
            $count = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM (SELECT 1 FROM (%s) AS s LIMIT %d) AS c', $index->source->query, $rows + 1)));
            if ($count > $rows) {
                return $missing ? sprintf('%s: %s, and its table is too large to do it here. Run bin/console fuzzphony:easyadmin --apply, in the background if you like: EasyAdmin\'s own search answers until it is done', $index->name, $state->value) : null;
            }
            $rows -= $missing ? $count : 0;
        }
        if (!$missing) {
            if ($index->hasFuzzy()) {
                $this->fuzzphony->engine()->rebuildVocabulary($index); // the words of the rows added since, for the closest spelling
            }

            return null;
        }
        if ($state === Freshness::NotApplied) {
            new SchemaPlan([...$this->fuzzphony->schema($index->name)->statements, $this->letWritersLog($index)])->apply($this->connection);
            if ($this->freshness->catchUp($index) !== Freshness::NotFilled) {
                return $index->name . ': updated';
            }
        }
        $told = microtime(true);

        // pruneEmpty: a table without rows has a finished index too, ready for the first one
        return sprintf('%s: %d rows indexed', $index->name, $this->fuzzphony->reindex($index->name, new ReindexOptions(pruneEmpty: true, onBatch: function (int $written) use ($index, $report, &$told): void {
            if ($report !== null && microtime(true) - $told > $this->silence) {
                $told = microtime(true);
                $report(sprintf('%s: %d rows so far', $index->name, $written));
            }
        }))->written);
    }

    /**
     * Often a migration runs as the owner of the tables and the application as a user with fewer rights. The trigger writes the change log
     * as the user who saves, so everyone who may write the table may add to the log, from the transaction that creates the trigger on:
     * otherwise every save would fail until somebody grants it. Reading the index is not granted here (docs/roles.md).
     */
    private function letWritersLog(IndexDefinition $index): Statement
    {
        $tables = array_unique(array_map(static fn(Watch $watch): string => sprintf('to_regclass(%s)', Sql::string(Ident::quote($watch->table))), $index->effectiveWatches()));

        return new Statement(sprintf(
            <<<'SQL'
                DO $fuzzphony$
                DECLARE
                    r record;
                BEGIN
                    FOR r IN SELECT DISTINCT a.grantee, CASE a.grantee WHEN 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END AS name
                               FROM pg_class AS c CROSS JOIN LATERAL (
                                   SELECT x.grantee, x.privilege_type FROM aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) AS x
                                   UNION ALL SELECT x.grantee, x.privilege_type FROM pg_attribute AS t CROSS JOIN LATERAL aclexplode(t.attacl) AS x WHERE t.attrelid = c.oid
                               ) AS a
                              WHERE c.oid IN (%1$s) AND a.privilege_type IN ('INSERT', 'UPDATE', 'DELETE', 'TRUNCATE') LOOP
                        IF NOT has_schema_privilege(r.grantee, %2$s, 'USAGE') THEN
                            EXECUTE 'GRANT USAGE ON SCHEMA ' || quote_ident(%2$s) || ' TO ' || r.name;
                        END IF;
                        IF NOT has_table_privilege(r.grantee, %3$s, 'INSERT') THEN
                            EXECUTE 'GRANT INSERT ON ' || %3$s || ' TO ' || r.name;
                        END IF;
                    END LOOP;
                END
                $fuzzphony$
                SQL,
            implode(', ', $tables),
            Sql::string($this->names->schema),
            Sql::string($this->names->watchLog()),
        ), 'Everyone who may write the table may add to the change log');
    }

    /**
     * The indexes no list uses any more. Whether another application on this database uses one cannot be told, so it takes the command.
     *
     * @return list<string>
     */
    private function orphans(bool $remove): array
    {
        if ($this->connection->fetchValue('SELECT to_regclass(:meta)', ['meta' => $this->names->meta()]) === null) {
            return []; // nothing was ever made here
        }
        $known = array_map(static fn(IndexDefinition $index): string => $index->name, [...$this->indexes->definitions()]);
        $applied = array_column($this->connection->fetchAll(sprintf("SELECT index_name FROM %s WHERE starts_with(index_name, :prefix)", $this->names->meta()), ['prefix' => AdminIndexes::PREFIX]), 'index_name');
        $lines = [];
        foreach (array_diff(array_map(Coerce::str(...), $applied), $known) as $name) {
            if ($this->fuzzphony->registry()->has($name)) {
                continue; // an index of the application that happens to have such a name
            }
            if (!$remove) {
                $lines[] = $name . ': no list of this application uses it any more. bin/console fuzzphony:easyadmin --apply removes it';
                continue;
            }
            // the definition is gone; the names of its objects follow from its own name and the type of its id
            foreach (IdType::cases() as $type) {
                $this->fuzzphony->engine()->dropSchema(IndexDefinition::builder($name)->fromTable('gone')->idType($type)->field('gone')->build())->apply($this->connection);
            }
            $lines[] = $name . ': removed, no list uses it any more';
        }

        return $lines;
    }

    /**
     * Two servers that deploy at the same moment: one does the work, the other leaves it to it.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T|null
     */
    private function alone(\Closure $work): mixed
    {
        $key = ['key' => 'fuzzphony:' . $this->names->schema . ':easyadmin'];
        if ($this->connection->fetchValue('SELECT pg_try_advisory_lock(hashtextextended(:key, 0))', $key) !== true) {
            return null;
        }
        try {
            return $work();
        } finally {
            $this->connection->execute('SELECT pg_advisory_unlock(hashtextextended(:key, 0))', $key);
        }
    }
}
