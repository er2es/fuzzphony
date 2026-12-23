<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\EasyAdmin;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Freshness;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\Schema\Names;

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
    ) {}

    /** @return list<string> what was done, a line per index; empty when everything was ready (or another process is at it) */
    public function run(): array
    {
        return $this->alone(function (): array {
            $done = [];
            foreach ($this->indexes->definitions() as $index) {
                try {
                    $line = $this->prepare($index);
                } catch (\Throwable $e) {
                    $line = sprintf('%s: %s%s', $index->name, self::FAILED, $e->getMessage()); // the others still get theirs
                }
                if ($line !== null) {
                    $done[] = $line;
                }
            }

            return [...$done, ...$this->removeOrphans()];
        }) ?? [];
    }

    /** One index, when its table has at most this many rows: a developer opens a list whose controller has just been written. */
    public function small(IndexDefinition $index, int $rows): bool
    {
        $count = Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM (SELECT 1 FROM (%s) AS s LIMIT %d) AS c', $index->source->query, $rows + 1)));

        return $count <= $rows && $this->alone(fn(): ?string => $this->prepare($index)) !== null;
    }

    private function prepare(IndexDefinition $index): ?string
    {
        $state = $this->freshness->state($index);
        if ($state === Freshness::NotApplied) {
            $this->fuzzphony->schema($index->name)->apply($this->connection);
            if ($this->freshness->state($index) !== Freshness::NotFilled) {
                return $index->name . ': updated';
            }
        } elseif ($state !== Freshness::NotFilled) {
            if ($index->hasFuzzy()) {
                $this->fuzzphony->engine()->rebuildVocabulary($index); // the words of the rows added since, for the closest spelling
            }

            return null;
        }

        return sprintf('%s: %d rows indexed', $index->name, $this->fuzzphony->reindex($index->name)->written);
    }

    /** @return list<string> */
    private function removeOrphans(): array
    {
        $known = array_map(static fn(IndexDefinition $index): string => $index->name, [...$this->indexes->definitions()]);
        $applied = array_column($this->connection->fetchAll(sprintf("SELECT index_name FROM %s WHERE starts_with(index_name, :prefix)", $this->names->meta()), ['prefix' => AdminIndexes::PREFIX]), 'index_name');
        $removed = [];
        foreach (array_diff(array_map(Coerce::str(...), $applied), $known) as $name) {
            if ($this->fuzzphony->registry()->has($name)) {
                continue; // an index of the application that happens to have such a name
            }
            // the definition is gone; the names of its objects follow from its own name and the type of its id
            foreach (IdType::cases() as $type) {
                $this->fuzzphony->engine()->dropSchema(IndexDefinition::builder($name)->fromTable('gone')->idType($type)->field('gone')->build())->apply($this->connection);
            }
            $removed[] = $name . ': removed, its controller is gone';
        }

        return $removed;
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
