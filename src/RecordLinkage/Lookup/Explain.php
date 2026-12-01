<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Lookup;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\LinkExplanation;
use Fuzzphony\RecordLinkage\Locale\LocalePack;

/** @internal The blocking statement of a probe, timed once and with the planner's lines (Linker::explain()). */
final class Explain
{
    /**
     * @param array<string, string> $probe
     */
    public static function of(PostgresEngine $engine, ProfileDefinition $definition, IndexDefinition $index, LocalePack $pack, array $probe, bool $analyze): ?LinkExplanation
    {
        $statement = (new Blocking($index, $engine->names(), $definition, $pack))
            ->statement(Probe::of($definition, $definition->fields(), $pack, $probe), $definition->fields(), null, null, $definition->candidates);
        if ($statement === null) {
            return null;
        }
        $started = hrtime(true);
        $engine->linkageRows($statement['sql'], $statement['params'], Blocking::TEXT_SIMILARITY);
        $ms = (hrtime(true) - $started) / 1e6;
        $lines = [];
        try {
            $engine->connection()->transactional(static function (Connection $c) use ($statement, $analyze, &$lines): void {
                $c->execute(sprintf("SELECT set_config('pg_trgm.word_similarity_threshold', '%s', true)", Blocking::TEXT_SIMILARITY));
                foreach ($c->fetchAll(($analyze ? 'EXPLAIN (ANALYZE, BUFFERS) ' : 'EXPLAIN (COSTS) ') . $statement['sql'], $statement['params']) as $row) {
                    $lines[] = Coerce::str(reset($row));
                }
            });
        } catch (\Throwable $e) {
            $lines = ['The plan could not be read (' . $e::class . ').'];
        }

        return new LinkExplanation($statement['sql'], $statement['params'], $statement['passes'], $ms, $lines);
    }
}
