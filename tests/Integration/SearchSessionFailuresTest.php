<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\SanitizedError;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Conformance\EngineConformanceTestCase;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;

/** What a search reports when the transaction around its statements, or the savepoint inside the caller's, cannot be closed. */
final class SearchSessionFailuresTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        PostgresTestCase::createFixtures($this->connection, EngineConformanceTestCase::fixtureRows());
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([Indexes::products('manual')]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex('products');
    }

    private function search(Connection $connection): int
    {
        $fuzzphony = new Fuzzphony(new PostgresEngine($connection), new IndexRegistry([Indexes::products('manual')]));

        return count($fuzzphony->in('products')->query('mouze')->get()->hits);
    }

    public function testAFailureOfTheCallersOwnCodeInsideTheSearchTransactionPassesAsItIs(): void
    {
        $engine = new PostgresEngine($this->connection);
        $session = new \ReflectionProperty($engine, 'session')->getValue($engine);
        self::assertInstanceOf(\Fuzzphony\Engine\Postgres\SearchSession::class, $session);

        try {
            $session->inTransaction(static function (): never {
                throw new \LogicException('the application\'s own error');
            });
            self::fail('the error passes');
        } catch (\LogicException $e) {
            self::assertSame('the application\'s own error', $e->getMessage());
        }
        self::assertFalse($this->connection->inTransaction(), 'and the transaction is rolled back');
    }

    public function testAFailingCommitIsAnEngineFailureOfTheSearch(): void
    {
        $failing = new class ($this->connection) implements Connection {
            public function __construct(private readonly Connection $inner) {}

            #[\Override]
            public function fetchAll(string $sql, array $params = []): array
            {
                return $this->inner->fetchAll($sql, $params);
            }

            #[\Override]
            public function fetchValue(string $sql, array $params = []): mixed
            {
                return $this->inner->fetchValue($sql, $params);
            }

            #[\Override]
            public function execute(string $sql, array $params = []): int
            {
                return $this->inner->execute($sql, $params);
            }

            #[\Override]
            public function transactional(callable $callback): mixed
            {
                $this->inner->transactional(fn(): mixed => $callback($this));

                throw new \PDOException('COMMIT failed');
            }

            #[\Override]
            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }
        };

        $this->expectException(EngineFailure::class);
        $this->search($failing);
    }

    public function testASavepointThatCannotBeReleasedInTheCallersTransactionIsAnEngineFailureAndTheTransactionIsKept(): void
    {
        $release = static function (string $sql): void {
            if (str_starts_with($sql, 'RELEASE SAVEPOINT')) {
                throw new \PDOException('release failed');
            }
        };
        $intercepting = new InterceptingConnection($this->connection, execute: $release);

        try {
            $intercepting->transactional(fn(): int => $this->search($intercepting));
            self::fail('EngineFailure expected');
        } catch (EngineFailure $e) {
            self::assertInstanceOf(SanitizedError::class, $e->getPrevious());
        }
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(1, $this->connection->fetchValue('SELECT 1'));
    }
}
