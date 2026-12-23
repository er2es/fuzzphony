<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Engine\Postgres\Inspection\ServerVersion;
use Fuzzphony\Engine\Postgres\Schema\Fingerprint;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use Fuzzphony\Engine\Postgres\Sql\Sql;

/**
 * @internal Whether an index holds its source as it is now, for a caller with a slower but complete answer to fall back on (the
 * EasyAdmin bridge). It works off what is waiting first, for a bounded time, so an application without a worker finds its own changes.
 */
final readonly class IndexFreshness
{
    private const int BATCH = 500;

    /** Before the fingerprint of the documents: the index was empty, and nobody could tell yet whether it should be. */
    private const string DOUBT = '?';

    /** Of ten milliseconds each, for the transactions of others. */
    private const int WAITS = 10;

    public function __construct(private Connection $connection, private Names $names, private Engine $engine) {}

    /** @param float $seconds how long the waiting changes may take */
    public function catchUp(IndexDefinition $index, float $seconds = 0.5): Freshness
    {
        [$state, $empty, $doubted] = $this->recorded($index);
        if ($state !== Freshness::Current) {
            return $state;
        }
        $state = $this->drain($index, $seconds);
        if (!$empty && !$doubted) {
            return $state;
        }
        // it was empty: only when nothing waits any more can be told whether rows are missing, and by then it is not empty
        $lost = $state === Freshness::Current && $this->lost($index);
        $mark = match (true) {
            $lost => '',
            $state === Freshness::Behind => self::DOUBT . Fingerprint::documents($index),
            default => Fingerprint::documents($index),
        };
        $this->connection->execute(
            sprintf('UPDATE %s SET documents_hash = :hash WHERE index_name = :index AND documents_hash <> :hash', $this->names->meta()),
            ['hash' => $mark, 'index' => $index->name],
        );

        return $lost ? Freshness::NotFilled : $state;
    }

    /** What the records of the schema say, without the changes that are waiting. */
    public function state(IndexDefinition $index): Freshness
    {
        try {
            [$state, $empty] = $this->recorded($index);

            return $empty && $state === Freshness::Current && $this->engine->queueSize($index) === 0 && $this->lost($index) ? Freshness::NotFilled : $state;
        } catch (\Throwable $e) {
            return ErrorSummary::denied($e) ? Freshness::Denied : throw $e;
        }
    }

    /** How many changes wait to be indexed; 0 when that cannot be told. */
    public function waiting(IndexDefinition $index): int
    {
        try {
            return $this->engine->queueSize($index);
        } catch (\Throwable) {
            return 0; // state() says why
        }
    }

    private function drain(IndexDefinition $index, float $seconds): Freshness
    {
        $deadline = microtime(true) + $seconds;
        for ($waits = 0; $waits < self::WAITS;) {
            if ($this->engine->processQueue($index, self::BATCH) === 0) {
                if ($this->engine->queueSize($index) === 0) {
                    return Freshness::Current;
                }
                // a transaction that has written and not ended yet holds back the changes after it: nearly all end within milliseconds
                ++$waits;
                usleep(10_000);
            }
            if (microtime(true) >= $deadline) {
                break;
            }
        }

        return $this->engine->queueSize($index) > 0 ? Freshness::Behind : Freshness::Current;
    }

    /** @return array{Freshness, bool, bool} whether the index has no row at all, and whether it had none when the last search left changes waiting */
    private function recorded(IndexDefinition $index): array
    {
        $sidecar = $this->names->sidecar($index);
        try {
            $applied = $this->connection->fetchValue('SELECT 1 WHERE to_regclass(:meta) IS NOT NULL AND to_regclass(:sidecar) IS NOT NULL', ['meta' => $this->names->meta(), 'sidecar' => $sidecar]) !== null;
        } catch (\Throwable $e) {
            return ServerVersion::problem($this->connection) === null ? throw $e : [Freshness::Unsupported, false, false];
        }
        $row = !$applied ? null : $this->connection->fetchAll(
            sprintf("SELECT layout_version, definition_hash, documents_hash, %s(chr(1078)) <> '' AS letters, NOT EXISTS (SELECT 1 FROM %s) AS empty FROM %s WHERE index_name = :index", $this->names->normFunction(), $this->names->sidecar($index), $this->names->meta()),
            ['index' => $index->name],
        )[0] ?? null;

        $doubted = $row !== null && Coerce::str($row['documents_hash']) === self::DOUBT . Fingerprint::documents($index);

        return [match (true) {
            $row === null,
            Coerce::int($row['layout_version']) !== PostgresSchemaGenerator::LAYOUT_VERSION,
            Coerce::str($row['definition_hash']) !== Fingerprint::definition($index) => Freshness::NotApplied,
            !$doubted && Coerce::str($row['documents_hash']) !== Fingerprint::documents($index) => Freshness::NotFilled,
            $row['letters'] !== true => Freshness::Locale,
            default => Freshness::Current,
        }, ($row['empty'] ?? true) === true, $doubted];
    }

    /**
     * Whether an index that was empty misses rows although no change is waiting: it was dropped and made again, truncated, or restored
     * without its rows, and the record of its last run outlived them.
     */
    private function lost(IndexDefinition $index): bool
    {
        return $this->connection->fetchValue(sprintf(
            'SELECT 1 FROM (%s) AS s WHERE NOT EXISTS (SELECT 1 FROM %s AS i WHERE i.id = s.%s) LIMIT 1',
            DocumentSql::raw($index),
            $this->names->sidecar($index),
            Sql::ident($index->source->idColumn),
        )) !== null;
    }
}
