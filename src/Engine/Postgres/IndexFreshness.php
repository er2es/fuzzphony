<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Fingerprint;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;

/**
 * @internal Whether an index holds its source as it is now, for a caller with a slower but complete answer to fall back on (the
 * EasyAdmin bridge). It works off what is waiting first, for a bounded time, so an application without a worker finds its own changes.
 */
final readonly class IndexFreshness
{
    private const int BATCH = 500;

    /** Of ten milliseconds each, for the transactions of others. */
    private const int WAITS = 10;

    public function __construct(private Connection $connection, private Names $names, private Engine $engine) {}

    /** @param float $seconds how long the waiting changes may take */
    public function catchUp(IndexDefinition $index, float $seconds = 0.5): Freshness
    {
        $state = $this->state($index);
        if ($state !== Freshness::Current) {
            return $state;
        }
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

    /** What the records of the schema say, without the changes that are waiting. */
    public function state(IndexDefinition $index): Freshness
    {
        $sidecar = $this->names->sidecar($index);
        $row = $this->connection->fetchValue('SELECT 1 WHERE to_regclass(:meta) IS NOT NULL AND to_regclass(:sidecar) IS NOT NULL', ['meta' => $this->names->meta(), 'sidecar' => $sidecar]) === null ? null : $this->connection->fetchAll(
            sprintf("SELECT layout_version, definition_hash, documents_hash, %s(chr(1078)) <> '' AS letters, EXISTS (SELECT 1 FROM %s) AS filled FROM %s WHERE index_name = :index", $this->names->normFunction(), $sidecar, $this->names->meta()),
            ['index' => $index->name],
        )[0] ?? null;

        return match (true) {
            $row === null,
            Coerce::int($row['layout_version']) !== PostgresSchemaGenerator::LAYOUT_VERSION,
            Coerce::str($row['definition_hash']) !== Fingerprint::definition($index) => Freshness::NotApplied,
            Coerce::str($row['documents_hash']) !== Fingerprint::documents($index),
            $row['filled'] !== true && $this->lost($index) => Freshness::NotFilled,
            $row['letters'] !== true => Freshness::Locale,
            default => Freshness::Current,
        };
    }

    /**
     * An empty index whose table has rows that are not waiting either: it was dropped and made again, truncated, or restored without its
     * rows, and the record of its last run outlived them.
     */
    private function lost(IndexDefinition $index): bool
    {
        return $this->connection->fetchValue(
            sprintf('SELECT 1 FROM (%s) AS s WHERE NOT EXISTS (SELECT 1 FROM %s AS q WHERE q.index_name = :index AND q.doc_id = CAST(s.id AS text)) LIMIT 1', $index->source->query, $this->names->queue()),
            ['index' => $index->name],
        ) !== null;
    }
}
