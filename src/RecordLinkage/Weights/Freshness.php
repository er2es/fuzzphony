<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;

/**
 * @internal (experimental) Whether the trained weights of a profile still fit: one place for the condition the doctor reports and the
 * condition `fuzzphony:linkage:train --if-stale` and the worker's retrain job act on (a retraining is due when a tenant has rows but no
 * weights, the profile changed since the training, or the row count drifted more than DRIFT).
 */
final readonly class Freshness
{
    /** A row count this much off the one at training time asks for a new training. */
    public const float DRIFT = 0.25;

    public function __construct(
        private Fuzzphony $fuzzphony,
        private ProfileRegistry $profiles,
        private Connection $connection,
        private Names $names,
    ) {}

    /**
     * @param list<array{tenant: string, version: int, active: bool, trained_at: string, index_name: string, rows_at_train: int, seed: int, weights: Weights, stats: array<array-key, mixed>}> $versions all versions of the profile
     */
    public function assess(ProfileDefinition $profile, IndexDefinition $index, array $versions): Assessment
    {
        $active = array_values(array_filter($versions, static fn(array $v): bool => $v['active']));
        $rows = $this->rows($index);
        $comparators = ComparatorFactory::build($profile, PackLoader::load($profile->locales, $this->profiles->localePaths(), $this->profiles->gazetteerPaths()));
        $hashes = Weights::hashes($profile, $comparators);
        $stale = [];
        $drift = [];
        $unhealthy = [];
        foreach ($active as $version) {
            $key = $version['tenant'];
            $problems = [...ProfileValidator::modelProblems($comparators, $version['weights']->model), ...ProfileValidator::hashProblems($hashes, $version['weights']->hashes)];
            if ($problems !== []) {
                $stale[$key] = $problems[0];
            }
            $now = $rows[$key] ?? 0;
            if (abs($now - $version['rows_at_train']) > self::DRIFT * max(1, $version['rows_at_train'])) {
                $drift[$key] = sprintf('%d rows at training, %d now', $version['rows_at_train'], $now);
            }
            $fallbacks = is_array($version['stats']['fallbacks'] ?? null) ? array_keys($version['stats']['fallbacks']) : [];
            $warnings = is_array($version['stats']['warnings'] ?? null) ? $version['stats']['warnings'] : [];
            if (($version['stats']['converged'] ?? false) !== true || $fallbacks !== [] || $warnings !== []) {
                $unhealthy[$key] = match (true) {
                    $fallbacks !== [] => 'kept at priors: ' . implode(', ', array_map(strval(...), $fallbacks)),
                    $warnings !== [] => Coerce::str(reset($warnings)),
                    default => 'EM did not converge',
                };
            }
        }
        $untrained = array_values(array_diff(array_keys($rows), array_map(static fn(array $v): string => $v['tenant'], $active)));

        return new Assessment($active, $untrained, $stale, $drift, $unhealthy);
    }

    /** Why a training of this profile and tenant key is due (see Assessment::reason()), else null. */
    public function reason(string $profile, string $tenantKey, WeightsStore $store): ?string
    {
        $definition = $this->profiles->get($profile);

        return $this->assess($definition, $this->fuzzphony->definition($definition->index), $store->versions($profile))->reason($tenantKey);
    }

    /** @return array<string, int> tenant key => rows of the index now */
    private function rows(IndexDefinition $index): array
    {
        $sidecar = $this->names->sidecar($index);
        if ($index->tenant === null) {
            return ['' => Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s', $sidecar)))];
        }
        $rows = [];
        $column = FilterCompiler::column($index->tenant);
        foreach ($this->connection->fetchAll(sprintf('SELECT %1$s AS t, count(*) AS n FROM %2$s WHERE %1$s IS NOT NULL GROUP BY 1', $column, $sidecar)) as $row) {
            $rows[Weights::tenantKey(is_int($row['t']) ? $row['t'] : Coerce::str($row['t']))] = Coerce::int($row['n']);
        }

        return $rows;
    }
}
