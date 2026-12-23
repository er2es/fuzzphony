<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Inspection;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Support\Coerce;

/** @internal Whether Fuzzphony can work on this database at all, asked before anything that only PostgreSQL understands. */
final class ServerVersion
{
    public const int MINIMUM = 150_000;

    /** @return string|null null when it can; a connection that fails altogether still throws */
    public static function problem(Connection $connection): ?string
    {
        $connection->fetchValue('SELECT 1');
        try {
            $version = Coerce::int($connection->fetchValue("SELECT current_setting('server_version_num')"));
        } catch (\Throwable) {
            return 'Fuzzphony needs PostgreSQL 15 or later, and this database is not PostgreSQL';
        }

        return $version < self::MINIMUM ? sprintf('Fuzzphony needs PostgreSQL 15 or later, and this is PostgreSQL %d', intdiv($version, 10_000)) : null;
    }
}
