<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\SharedWatch;
use PHPUnit\Framework\TestCase;

/** @internal */
final class PostgresTestCase
{
    private static ?string $dsn = null;

    /**
     * FUZZPHONY_TEST_DSN, or -- under Infection's parallel runner, which sets TEST_TOKEN (1, 2, 3,
     * ...) per worker process -- a per-process database derived from it, created on first use.
     * Without TEST_TOKEN this is exactly FUZZPHONY_TEST_DSN; every other integration test helper
     * (DoctrineTestCase, the worker connection in TruncateSyncTest) calls this too, so every
     * connection in one worker process lands on the same database.
     */
    public static function dsn(): string
    {
        if (self::$dsn !== null) {
            return self::$dsn;
        }

        $dsn = getenv('FUZZPHONY_TEST_DSN');
        if (!is_string($dsn) || $dsn === '') {
            TestCase::markTestSkipped('Set FUZZPHONY_TEST_DSN to a disposable PostgreSQL 15+ database to run integration tests (see docker-compose.yml).');
        }

        self::assertDisposable($dsn);

        $token = getenv('TEST_TOKEN');

        if (!is_string($token) || !ctype_digit($token)) {
            return self::$dsn = $dsn;
        }

        // FUZZPHONY_TEST_PORT_BASE: one PostgreSQL server per worker (port base + token, same database name). A snapshot's xmin
        // is cluster-wide, so a transaction open in one worker's database delays the change-log drain of another's: workers
        // that share a server see queue-sync tests fail at random. Without it, one database per worker on the one server.
        $portBase = getenv('FUZZPHONY_TEST_PORT_BASE');
        if (is_string($portBase) && ctype_digit($portBase)) {
            $dsn = preg_replace('/port=\d+/', 'port=' . ((int) $portBase + (int) $token), $dsn) ?? $dsn;

            return self::$dsn = $dsn;
        }

        return self::$dsn = self::perProcessDsn($dsn, $token);
    }

    /**
     * Refuses (hard failure, not a skip) to run destructive integration tests against a database
     * whose name doesn't contain "test", checked before any connection is made and before any
     * per-worker database is created. The check is a plain case-insensitive substring match, so
     * "contest" passes too -- it only has to keep someone from pointing FUZZPHONY_TEST_DSN at a
     * real database, not parse names precisely. A DSN without "dbname=" is refused as well (an
     * empty name never contains "test"), because the default database would then be the user's own.
     */
    public static function assertDisposable(string $dsn): void
    {
        $name = self::dbName($dsn);
        if (stripos($name, 'test') === false) {
            TestCase::fail(sprintf(
                'Refusing to run destructive integration tests against database "%s": its name must contain "test" (see CONTRIBUTING.md).',
                $name,
            ));
        }
    }

    private static function dbName(string $dsn): string
    {
        $matched = preg_match('/dbname=([^;]+)/', $dsn, $match);

        return $matched === 1 ? $match[1] : '';
    }

    /**
     * A cluster-wide name (a role) made unique per test worker: roles are shared by every database of the
     * cluster, so two workers (ParaTest, Infection: TEST_TOKEN 1, 2, ...) must not create or drop the same one.
     * Without TEST_TOKEN the name is returned unchanged.
     */
    public static function role(string $base): string
    {
        $token = getenv('TEST_TOKEN');

        return is_string($token) && ctype_digit($token) ? $base . '_w' . $token : $base;
    }

    /**
     * The environment of a child PHP process of a test: the parent's, with FUZZPHONY_TEST_DSN set to the
     * per-worker database (dsn()) and TEST_TOKEN removed (the DSN already names that database, a child must not derive
     * a second one from it), so a child works on the very database the test prepared.
     *
     * @return array<string, string>
     */
    public static function childEnv(): array
    {
        $env = ['FUZZPHONY_TEST_DSN' => self::dsn()] + getenv();
        unset($env['TEST_TOKEN']);

        return $env;
    }

    public static function connect(): Connection
    {
        return PdoConnection::fromDsn(self::dsn());
    }

    /** Moves what the shared trigger logged into the index queue (what a worker does before it takes a batch); nothing for an index outside the shared trigger. */
    public static function drain(Connection $connection, IndexDefinition $index): int
    {
        return SharedWatch::applies($index) ? Coerce::int($connection->fetchValue(sprintf('SELECT %s()', (new Names())->drainFunction($index)))) : 0;
    }

    /** @param array{brands: list<array{int, string}>, products: list<array{int, string, string, int, int, bool, float, string}>} $rows */
    public static function createFixtures(Connection $connection, array $rows): void
    {
        $connection->execute('DROP TABLE IF EXISTS fz_product, fz_brand, fuzzphony_products, fuzzphony_products__vocab, fuzzphony_products__next, fuzzphony_products__changes, fuzzphony_queue, fuzzphony_watches, fuzzphony_watch_log, fuzzphony_meta CASCADE');
        $connection->execute("CREATE TABLE fz_brand (id bigint PRIMARY KEY, name text NOT NULL, country text NOT NULL DEFAULT '')");
        $connection->execute(<<<'SQL'
            CREATE TABLE fz_product (
                id bigint PRIMARY KEY, name text NOT NULL, description text, brand_id bigint NOT NULL REFERENCES fz_brand,
                price integer NOT NULL, in_stock boolean NOT NULL, popularity real NOT NULL, published_at timestamptz NOT NULL
            )
            SQL);
        foreach ($rows['brands'] as [$id, $name]) {
            $connection->execute('INSERT INTO fz_brand VALUES (:id, :name)', ['id' => $id, 'name' => $name]);
        }
        foreach ($rows['products'] as [$id, $name, $description, $brand, $price, $inStock, $popularity, $published]) {
            $connection->execute(
                'INSERT INTO fz_product VALUES (:id, :name, :description, :brand, :price, :stock, :popularity, :published)',
                ['id' => $id, 'name' => $name, 'description' => $description, 'brand' => $brand, 'price' => $price, 'stock' => $inStock, 'popularity' => $popularity, 'published' => (new \DateTimeImmutable($published))->format(DATE_ATOM)],
            );
        }
    }

    /**
     * Swaps in a "{dbname}_t{token}" database, connecting with the original $dsn (an admin
     * connection to the always-present base database) to create it if it doesn't exist yet.
     * Two workers can race here on a fresh database; CREATE DATABASE is not transactional, so the
     * loser just gets "database already exists" (SQLSTATE 42P04), which is not an error for us.
     */
    private static function perProcessDsn(string $dsn, string $token): string
    {
        if (!ctype_digit($token)) {
            return $dsn;
        }

        $matched = preg_match('/dbname=([^;]+)/', $dsn, $match);
        if ($matched !== 1) {
            return $dsn;
        }

        $perProcessName = $match[1] . '_t' . $token;

        $admin = new \PDO($dsn, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        try {
            $template = getenv('FUZZPHONY_TEST_TEMPLATE'); // optional: a prepared database (with the extensions) to clone, faster than an empty one
            $admin->exec('CREATE DATABASE "' . $perProcessName . '"' . (is_string($template) && preg_match('/^\w+$/', $template) === 1 ? ' TEMPLATE "' . $template . '"' : ''));
        } catch (\PDOException $e) {
            $sqlState = $e->errorInfo[0] ?? null;
            if (!is_string($sqlState) || $sqlState !== '42P04') {
                throw $e;
            }
        }

        return str_replace($match[0], 'dbname=' . $perProcessName, $dsn);
    }
}
