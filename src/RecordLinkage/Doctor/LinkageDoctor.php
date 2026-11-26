<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Doctor;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\FilterCompiler;
use Fuzzphony\RecordLinkage\Definition\ComparatorFactory;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileValidator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Weights\Weights;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

/**
 * @internal (experimental) The record-linkage checks of fuzzphony:doctor, per profile on an index: the profile fits the index; the weights
 * table exists; trained weights are there (per tenant on a tenant-scoped index), fit the profile's comparators (else lookups are refused:
 * retrain), were trained on about as many rows as there are now (25 %), converged and kept no comparator at its priors.
 */
final readonly class LinkageDoctor
{
    /** A row count this much off the one at training time asks for a new training. */
    public const float DRIFT = 0.25;

    public function __construct(
        private Fuzzphony $fuzzphony,
        private ProfileRegistry $profiles,
        private Connection $connection,
        private Names $names,
    ) {}

    /** @return list<Check> */
    public function checks(IndexDefinition $index): array
    {
        $checks = [];
        $store = new WeightsStore($this->connection, $this->names);
        $exists = null;
        foreach ($this->profiles->all() as $profile) {
            if ($profile->index !== $index->name) {
                continue;
            }
            $name = sprintf('Linkage "%s"', $profile->name);
            $problems = ProfileValidator::problems($profile, $index, $this->profiles->localePaths(), array_keys($this->fuzzphony->registry()->all()));
            if ($problems !== []) {
                $checks[] = Check::error($name . ' profile', implode('; ', $problems), 'fix the profile (fuzzphony.linkage.profiles or its #[AsLinkProfile] class)');
                continue;
            }
            $checks[] = Check::ok($name . ' profile', 'fits the index');
            $exists ??= $store->exists();
            $checks[] = $exists
                ? $this->weights($profile, $index, $store)
                : Check::error($name . ' weights', 'the weights table is missing', 'run bin/console fuzzphony:schema --apply');
        }

        return $checks;
    }

    private function weights(ProfileDefinition $profile, IndexDefinition $index, WeightsStore $store): Check
    {
        $name = sprintf('Linkage "%s" weights', $profile->name);
        $train = sprintf('run bin/console fuzzphony:linkage:train %s%s', $profile->name, $index->tenant === null ? '' : ' --all-tenants');
        try {
            $versions = $store->versions($profile->name);
        } catch (\JsonException|FuzzphonyException $e) {
            return Check::error($name, 'a stored weights row cannot be read (hand-edited?): ' . $e->getMessage(), $train . ' (retrain), or delete the row');
        }
        $active = array_values(array_filter($versions, static fn(array $v): bool => $v['active']));
        $rows = $this->rows($index);
        $untrained = array_values(array_diff(array_keys($rows), array_map(static fn(array $v): string => $v['tenant'], $active)));
        if ($active === []) {
            return Check::warning($name, 'not trained: lookups are refused (LinkageNotTrained)', $train);
        }
        $comparators = ComparatorFactory::build($profile, PackLoader::load($profile->locales, $this->profiles->localePaths()));
        $hashes = Weights::hashes($profile, $comparators);
        $stale = [];
        $drift = [];
        $unhealthy = [];
        foreach ($active as $version) {
            $problems = [...ProfileValidator::modelProblems($comparators, $version['weights']->model), ...ProfileValidator::hashProblems($hashes, $version['weights']->hashes)];
            if ($problems !== []) {
                $stale[] = $problems[0];
            }
            $now = $rows[$version['tenant']] ?? 0;
            if (abs($now - $version['rows_at_train']) > self::DRIFT * max(1, $version['rows_at_train'])) {
                $drift[] = sprintf('%d rows at training, %d now', $version['rows_at_train'], $now);
            }
            $fallbacks = is_array($version['stats']['fallbacks'] ?? null) ? array_keys($version['stats']['fallbacks']) : [];
            $warnings = is_array($version['stats']['warnings'] ?? null) ? $version['stats']['warnings'] : [];
            if (($version['stats']['converged'] ?? false) !== true || $fallbacks !== [] || $warnings !== []) {
                $unhealthy[] = match (true) {
                    $fallbacks !== [] => 'kept at priors: ' . implode(', ', array_map(strval(...), $fallbacks)),
                    $warnings !== [] => Coerce::str(reset($warnings)),
                    default => 'EM did not converge',
                };
            }
        }
        $scope = static fn(array $list): string => count($active) === 1 ? '' : sprintf(' (%d of %d tenants)', count($list), count($active));
        if ($stale !== []) {
            return Check::error($name, sprintf('the profile changed since the training, lookups are refused%s: %s', $scope($stale), $stale[0]), $train . ' (retrain)');
        }
        if ($untrained !== []) {
            return Check::warning($name, sprintf('%d tenant(s) with rows have no trained weights: their lookups are refused', count($untrained)), $train);
        }
        if ($drift !== []) {
            return Check::warning($name, sprintf('the row count drifted more than %d %% since the training%s: %s', (int) (self::DRIFT * 100), $scope($drift), $drift[0]), $train . ' (retrain)');
        }
        if ($unhealthy !== []) {
            return Check::warning($name, sprintf('the training was not clean%s: %s', $scope($unhealthy), $unhealthy[0]), 'look at fuzzphony:linkage:weights ' . $profile->name . ' --version=<n>, then train again (more --sample, --max-iterations)');
        }

        return Check::ok($name, count($active) === 1 ? sprintf('version %d active', $active[0]['version']) : sprintf('%d tenants trained', count($active)));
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
