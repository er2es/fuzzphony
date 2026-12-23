<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\Freshness;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use PHPUnit\Framework\TestCase;

/** An index says "ready" only when it holds every row as it is. */
final class IndexFreshnessTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->tearDown();
        $this->connection->execute('CREATE TABLE fz_fresh (id bigint PRIMARY KEY, name text, note text)');
        $this->connection->execute("INSERT INTO fz_fresh SELECT n, 'name ' || n FROM generate_series(1, 1200) AS n");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_fresh, fuzzphony_fz_fresh CASCADE');
        if ($this->connection->fetchValue("SELECT to_regclass('fuzzphony_meta')") !== null) {
            $this->connection->execute("DELETE FROM fuzzphony_meta WHERE index_name = 'fz_fresh'");
            $this->connection->execute("DELETE FROM fuzzphony_queue WHERE index_name = 'fz_fresh'");
        }
    }

    public function testTheWayFromNothingToReadyAndBack(): void
    {
        $index = self::index('name');
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $freshness = new IndexFreshness($this->connection, new Names(), $fuzzphony->engine());
        self::assertSame(Freshness::NotApplied, $freshness->catchUp($index), 'nothing is applied');

        $fuzzphony->schema()->apply($this->connection);
        self::assertSame(Freshness::NotFilled, $freshness->catchUp($index), 'applied, never filled');

        $fuzzphony->reindex('fz_fresh');
        self::assertSame(Freshness::Current, $freshness->catchUp($index));

        $this->connection->execute("UPDATE fz_fresh SET name = 'renamed' WHERE id = 7");
        self::assertSame(Freshness::Current, $freshness->catchUp($index), 'the change is worked off');
        self::assertSame(['7'], array_map(strval(...), $fuzzphony->in('fz_fresh')->query('renamed')->get()->ids()));

        $this->connection->execute("UPDATE fz_fresh SET name = 'all ' || id");
        self::assertSame(Freshness::Behind, $freshness->catchUp($index, 0.0), 'more changes than the time allows');
        self::assertSame(Freshness::Current, $freshness->catchUp($index, 20.0));

        self::assertSame(Freshness::NotApplied, $freshness->catchUp(self::index('name', 'note')), 'a definition that was not applied');
        $this->connection->execute('DROP TABLE fuzzphony_fz_fresh');
        self::assertSame(Freshness::NotApplied, $freshness->catchUp($index), 'its table is gone');
    }

    public function testAnotherTransactionThatIsStillWritingIsWaitedForBriefly(): void
    {
        $index = self::index('name');
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex('fz_fresh');
        $freshness = new IndexFreshness($this->connection, new Names(), $fuzzphony->engine());

        $other = PostgresTestCase::connect();
        $other->transactional(function (Connection $other) use ($freshness, $index): void {
            $other->execute("UPDATE fz_fresh SET name = 'later' WHERE id = 1");
            $this->connection->execute("UPDATE fz_fresh SET name = 'saved' WHERE id = 2");
            $start = microtime(true);
            self::assertSame(Freshness::Behind, $freshness->catchUp($index), 'a saved row must not be missing from a search');
            self::assertLessThan(0.5, microtime(true) - $start);
        });
        self::assertSame(Freshness::Current, $freshness->catchUp($index));
    }

    private static function index(string ...$fields): IndexDefinition
    {
        $builder = IndexDefinition::builder('fz_fresh')->fromTable('fz_fresh')->language('simple');
        foreach ($fields as $field) {
            $builder->field($field);
        }

        return $builder->build();
    }
}
