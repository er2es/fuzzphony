<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Schema\SchemaPlan;
use Fuzzphony\Core\Schema\Statement;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Exception\TrainingRefused;
use Fuzzphony\RecordLinkage\Scoring\Model;
use Fuzzphony\RecordLinkage\Training\TrainingResult;

/**
 * @internal (experimental) The stored weights versions (admin connection: training, activation, rollback; the doctor reads them).
 *
 * One row per profile, tenant ('' on an index without tenant scoping, else Weights::tenantKey()) and version; at most one active per
 * profile and tenant (a partial unique index). A new version is written and activated in ONE transaction, under a transaction-level
 * advisory lock per profile and tenant, so a reader sees the old active version or the new one, never none or two; the last KEEP versions
 * (and always the active one) are kept.
 *
 * params = {lambda, comparators: [{field, hash, levels: [{level, m, u}], freq: {term: u multiplier}}]}; stats = TrainingResult::$stats.
 */
final readonly class WeightsStore
{
    public const int KEEP = 5;

    public function __construct(
        private Connection $connection,
        private Names $names,
    ) {}

    /** The DDL of the weights table (fuzzphony:schema includes it only when linkage is configured). */
    public static function schema(Names $names): SchemaPlan
    {
        $table = $names->linkageWeights();

        return new SchemaPlan([
            new Statement(
                <<<SQL
                    CREATE TABLE IF NOT EXISTS {$table} (
                      profile text NOT NULL,
                      tenant text NOT NULL DEFAULT '',
                      version int NOT NULL,
                      active boolean NOT NULL DEFAULT false,
                      trained_at timestamptz NOT NULL DEFAULT now(),
                      index_name text NOT NULL,
                      rows_at_train bigint NOT NULL,
                      seed bigint NOT NULL,
                      params jsonb NOT NULL,
                      stats jsonb NOT NULL,
                      PRIMARY KEY (profile, tenant, version)
                    )
                    SQL,
                'Create the record-linkage weights table',
            ),
            new Statement(
                sprintf('CREATE UNIQUE INDEX IF NOT EXISTS %s ON %s (profile, tenant) WHERE active', $names->linkageWeightsActiveName(), $table),
                'At most one active weights version per profile and tenant',
            ),
        ]);
    }

    /**
     * Stores a training result as the next version of its profile and tenant and activates it (one transaction); with $activate false it
     * is only stored (a run that did not converge: the active version stays, `--activate=<n> --force` takes it later).
     *
     * @return int the new version
     */
    public function save(TrainingResult $result, bool $activate = true): int
    {
        return $this->connection->transactional(function (Connection $c) use ($result, $activate): int {
            $this->lock($c, $result->profile, $result->tenantKey);
            $key = ['profile' => $result->profile, 'tenant' => $result->tenantKey];
            $version = Coerce::int($c->fetchValue(sprintf('SELECT coalesce(max(version), 0) + 1 FROM %s WHERE profile = :profile AND tenant = :tenant', $this->names->linkageWeights()), $key));
            $c->execute(
                sprintf('INSERT INTO %s (profile, tenant, version, index_name, rows_at_train, seed, params, stats) VALUES (:profile, :tenant, :version, :index, :rows, :seed, CAST(:params AS jsonb), CAST(:stats AS jsonb))', $this->names->linkageWeights()),
                [...$key, 'version' => $version, 'index' => $result->index, 'rows' => $result->rows, 'seed' => $result->seed, 'params' => json_encode(self::encode($result->model, $result->hashes), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION), 'stats' => json_encode($result->stats, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)],
            );
            if ($activate) {
                $this->switchTo($c, $result->profile, $result->tenantKey, $version);
            }
            $c->execute(
                sprintf('DELETE FROM %1$s WHERE profile = :profile AND tenant = :tenant AND NOT active AND version NOT IN (SELECT version FROM %1$s WHERE profile = :profile AND tenant = :tenant ORDER BY version DESC LIMIT %2$d)', $this->names->linkageWeights(), self::KEEP),
                $key,
            );

            return $version;
        });
    }

    /**
     * Makes a stored version the active one (a rollback, or back again).
     *
     * @throws InvalidQuery no such version
     */
    public function activate(string $profile, string $tenantKey, int $version): void
    {
        $this->connection->transactional(function (Connection $c) use ($profile, $tenantKey, $version): void {
            $this->lock($c, $profile, $tenantKey);
            $exists = $c->fetchValue(sprintf('SELECT 1 FROM %s WHERE profile = :profile AND tenant = :tenant AND version = :version', $this->names->linkageWeights()), ['profile' => $profile, 'tenant' => $tenantKey, 'version' => $version]);
            if ($exists === null || $exists === false) {
                throw new InvalidQuery(sprintf('Linkage profile "%s" has no stored weights version %d%s.', $profile, $version, $tenantKey === '' ? '' : ' for this tenant'));
            }
            $this->switchTo($c, $profile, $tenantKey, $version);
        });
    }

    /**
     * The stored versions, newest first (all tenants when $tenantKey is null).
     *
     * @return list<array{tenant: string, version: int, active: bool, trained_at: string, index_name: string, rows_at_train: int, seed: int, weights: Weights, stats: array<array-key, mixed>}>
     */
    public function versions(string $profile, ?string $tenantKey = null, ?int $version = null): array
    {
        $where = ['profile = :profile'];
        $params = ['profile' => $profile];
        if ($tenantKey !== null) {
            $where[] = 'tenant = :tenant';
            $params['tenant'] = $tenantKey;
        }
        if ($version !== null) {
            $where[] = 'version = :version';
            $params['version'] = $version;
        }
        $rows = $this->connection->fetchAll(sprintf(
            "SELECT tenant, version, active, to_char(trained_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS trained_at, index_name, rows_at_train, seed, CAST(params AS text) AS params, CAST(stats AS text) AS stats FROM %s WHERE %s ORDER BY tenant, version DESC",
            $this->names->linkageWeights(),
            implode(' AND ', $where),
        ), $params);

        return array_map(static fn(array $row): array => [
            'tenant' => Coerce::str($row['tenant']),
            'version' => Coerce::int($row['version']),
            'active' => $row['active'] === true || $row['active'] === 't',
            'trained_at' => Coerce::str($row['trained_at']),
            'index_name' => Coerce::str($row['index_name']),
            'rows_at_train' => Coerce::int($row['rows_at_train']),
            'seed' => Coerce::int($row['seed']),
            'weights' => self::decode(Coerce::int($row['version']), Coerce::str($row['params'])),
            'stats' => self::array(json_decode(Coerce::str($row['stats']), true, 512, \JSON_THROW_ON_ERROR)),
        ], $rows);
    }

    /**
     * Runs a training of one profile and tenant at a time (a session-level advisory lock on the admin connection).
     *
     * @template T
     *
     * @param callable(): T $train
     *
     * @return T
     *
     * @throws TrainingRefused another training of the same profile and tenant is running
     */
    public function exclusively(string $profile, string $tenantKey, callable $train): mixed
    {
        $key = $this->names->linkageLockKey('linkage-train', $profile, $tenantKey);
        if ($this->connection->fetchValue('SELECT pg_try_advisory_lock(hashtextextended(:key, 0))', ['key' => $key]) !== true) {
            throw new TrainingRefused(sprintf('A training of linkage profile "%s"%s is already running.', $profile, $tenantKey === '' ? '' : ' for this tenant'));
        }
        try {
            return $train();
        } finally {
            $this->connection->fetchValue('SELECT pg_advisory_unlock(hashtextextended(:key, 0))', ['key' => $key]);
        }
    }

    /** Whether the weights table exists (schema applied with linkage configured). */
    public function exists(): bool
    {
        return $this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $this->names->linkageWeights()]) === true;
    }

    /**
     * The params document. Fields and levels are lists: jsonb orders object keys by length, and the model's order is the profile's (the
     * order of the explanation) and the comparator's (best level first).
     *
     * @param array<string, string> $hashes
     *
     * @return array{lambda: float, comparators: list<array{field: string, hash: string|null, levels: list<array{level: string, m: float, u: float}>, freq: array<string, float>}>}
     */
    public static function encode(Model $model, array $hashes): array
    {
        $comparators = [];
        foreach ($model->params as $field => $levels) {
            $comparators[] = [
                'field' => (string) $field,
                'hash' => $hashes[$field] ?? null,
                'levels' => array_map(static fn(string $level, array $mu): array => ['level' => $level, 'm' => $mu[0], 'u' => $mu[1]], array_map(strval(...), array_keys($levels)), $levels),
                'freq' => $model->freq[$field] ?? [],
            ];
        }

        return ['lambda' => $model->lambda, 'comparators' => $comparators];
    }

    /** The weights of a stored params document (a hand-edited one that does not fit fails as an InvalidDefinition of the model). */
    public static function decode(int $version, string $json): Weights
    {
        $document = self::array(json_decode($json, true, 512, \JSON_THROW_ON_ERROR));
        $params = [];
        $freq = [];
        $hashes = [];
        foreach (self::array($document['comparators'] ?? []) as $comparator) {
            $comparator = self::array($comparator);
            $field = Coerce::str($comparator['field'] ?? '');
            $params[$field] = [];
            foreach (self::array($comparator['levels'] ?? []) as $level) {
                $level = self::array($level);
                $params[$field][Coerce::str($level['level'] ?? '')] = [Coerce::float($level['m'] ?? 0), Coerce::float($level['u'] ?? 0)];
            }
            foreach (self::array($comparator['freq'] ?? []) as $term => $ratio) {
                $freq[$field][(string) $term] = Coerce::float($ratio);
            }
            if (is_string($comparator['hash'] ?? null)) {
                $hashes[$field] = $comparator['hash'];
            }
        }

        return new Weights($version, new Model(Coerce::float($document['lambda'] ?? 0), $params, $freq), $hashes);
    }

    /** @return array<array-key, mixed> */
    private static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function lock(Connection $c, string $profile, string $tenantKey): void
    {
        $c->fetchValue('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => $this->names->linkageLockKey('linkage-weights', $profile, $tenantKey)]);
    }

    /** Two statements: the partial unique index is checked per row, so the old active row is switched off first. */
    private function switchTo(Connection $c, string $profile, string $tenantKey, int $version): void
    {
        $key = ['profile' => $profile, 'tenant' => $tenantKey];
        $c->execute(sprintf('UPDATE %s SET active = false WHERE profile = :profile AND tenant = :tenant AND active', $this->names->linkageWeights()), $key);
        $c->execute(sprintf('UPDATE %s SET active = true WHERE profile = :profile AND tenant = :tenant AND version = :version', $this->names->linkageWeights()), [...$key, 'version' => $version]);
    }
}
