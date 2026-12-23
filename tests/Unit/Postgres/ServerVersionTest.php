<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Postgres;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Database\PdoConnection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Engine\Postgres\Freshness;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\Inspection\ServerVersion;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ServerVersionTest extends TestCase
{
    #[TestWith(['150000', null])]
    #[TestWith(['180001', null])]
    #[TestWith(['140012', 'Fuzzphony needs PostgreSQL 15 or later, and this is PostgreSQL 14'])]
    public function testTheVersionDecides(string $version, ?string $problem): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('fetchValue')->willReturn($version);

        self::assertSame($problem, ServerVersion::problem($connection));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testAnotherDatabaseIsNamedAsTheReason(): void
    {
        $connection = PdoConnection::fromDsn('sqlite::memory:');
        self::assertSame('Fuzzphony needs PostgreSQL 15 or later, and this database is not PostgreSQL', ServerVersion::problem($connection));

        $index = IndexDefinition::builder('customers')->fromTable('customer')->language('simple')->field('name')->build();
        $freshness = new IndexFreshness($connection, new Names(), new PostgresEngine($connection));
        self::assertSame([Freshness::Unsupported, Freshness::Unsupported], [$freshness->state($index), $freshness->catchUp($index)]);
    }

    public function testALostConnectionIsNotTakenForAnotherDatabase(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('fetchValue')->willThrowException(new \RuntimeException('connection refused'));

        $this->expectExceptionMessage('connection refused');
        ServerVersion::problem($connection);
    }
}
