<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\Watch;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Engine\Postgres\Schema\SharedWatch;

/** @internal The doctor's definition-level checks of composite ids and watch keys (no database access, no values). */
final class CompositeKeyChecks
{
    /**
     * @param list<IndexDefinition> $all every index of the registry
     *
     * @return list<Check>
     */
    public static function of(IndexDefinition $index, array $all): array
    {
        if (!SharedWatch::compositeKeyed($index)) {
            return [];
        }
        $checks = [];
        $key = $index->compositeKey();
        if ($key !== null) {
            $checks[] = Check::ok('Composite key', sprintf('id (%s)', implode(', ', $key->names())));
            $granted = array_values(array_filter(
                $index->fields,
                static fn($f): bool => $f->granted !== null && (in_array($f->column(), $key->names(), true) || in_array($f->name, $key->names(), true)),
            ));
            if ($granted !== []) {
                $checks[] = Check::warning(
                    'Composite key',
                    sprintf('field %s is guarded by "granted" but is part of the id: the key stays visible in every hit', implode(', ', array_map(static fn($f): string => $f->name, $granted))),
                    'use a key part that is not a granted field, or accept that the key is visible',
                );
            }
        }
        if ($index->sync === SyncMode::Queue || $index->sync === SyncMode::Trigger) {
            $checks[] = Check::ok('Composite triggers', 'its own statement-level triggers queue the keys (the shared log is not used); see docs/sync.md#the-write-cost-of-a-composite-key');
        }
        if ($index->sync === SyncMode::Queue) {
            $mine = array_unique(array_map(static fn(Watch $w): string => $w->table, $index->effectiveWatches()));
            foreach ($mine as $table) {
                $others = [];
                foreach ($all as $other) {
                    if ($other->name !== $index->name && $other->sync === SyncMode::Queue && SharedWatch::compositeKeyed($other)
                        && array_any($other->effectiveWatches(), static fn(Watch $w): bool => $w->table === $table)) {
                        $others[] = $other->name;
                    }
                }
                if ($others !== []) {
                    $checks[] = Check::warning(
                        'Composite triggers',
                        sprintf('table %s is also watched by the composite index(es) %s: every write queues keys for each of them (write cost, lock waits)', $table, implode(', ', $others)),
                        'see docs/sync.md#the-write-cost-of-a-composite-key',
                    );
                }
            }
        }

        return $checks;
    }
}
