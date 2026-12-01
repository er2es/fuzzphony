<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\LinkWeights;

/** @internal The active trained weights of a profile as a read model (Linker::activeWeights()); a database error is thrown, only a missing table gives null. */
final class ActiveWeightsReader
{
    public static function read(Connection $connection, Names $names, string $profile, int|string|null $tenant): ?LinkWeights
    {
        $store = new WeightsStore($connection, $names);
        if (!$store->exists()) {
            return null;
        }
        $versions = $store->versions($profile, Weights::tenantKey($tenant));
        foreach ($versions as $v) {
            if (!$v['active']) {
                continue;
            }
            $model = $v['weights']->model;
            $levels = [];
            foreach ($model->params as $field => $perLevel) {
                foreach ($perLevel as $level => [$m, $u]) {
                    $levels[$field][$level] = ['m' => $m, 'u' => $u, 'weight' => log($m / $u, 2)];
                }
            }
            $fallbacks = [];
            foreach (is_array($v['stats']['fallbacks'] ?? null) ? $v['stats']['fallbacks'] : [] as $field => $why) {
                $fallbacks[(string) $field] = Coerce::str($why);
            }

            return new LinkWeights($v['version'], $v['trained_at'], $v['rows_at_train'], $model->lambda, $model->priorWeight(), Coerce::int($v['stats']['lambda_iterations'] ?? 0), ($v['stats']['converged'] ?? false) === true, $fallbacks, $levels);
        }

        return null;
    }
}
