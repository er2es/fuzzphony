<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;

/**
 * @internal (experimental) The active trained weights from the weights table (the bundle's provider when linkage is configured; the
 * search role reads it). One small round trip per lookup asks for the active version; its parameters are parsed once per process and
 * version (an activation or rollback is seen by the next lookup, a cached version is not sent again).
 */
final class PostgresWeights implements WeightsProvider
{
    /** @var array<string, Weights> per profile and tenant key, the last version read */
    private array $cache = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Names $names,
    ) {}

    #[\Override]
    public function active(string $profile, int|string|null $tenant): ?Weights
    {
        $key = $profile . "\0" . Weights::tenantKey($tenant);
        $cached = $this->cache[$key] ?? null;
        $rows = $this->connection->fetchAll(
            sprintf('SELECT version, CASE WHEN version = :cached THEN NULL ELSE CAST(params AS text) END AS params FROM %s WHERE profile = :profile AND tenant = :tenant AND active', $this->names->linkageWeights()),
            ['cached' => $cached === null ? 0 : $cached->version, 'profile' => $profile, 'tenant' => Weights::tenantKey($tenant)],
        );
        if ($rows === []) {
            unset($this->cache[$key]);

            return null;
        }
        $version = Coerce::int($rows[0]['version']);
        if ($cached !== null && $cached->version === $version) {
            return $cached;
        }

        return $this->cache[$key] = WeightsStore::decode($version, Coerce::str($rows[0]['params']));
    }

    /** Forgets the parsed versions (kernel.reset, or a test). */
    public function resetCaches(): void
    {
        $this->cache = [];
    }
}
