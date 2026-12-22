<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\TextConfigCache;
use PHPUnit\Framework\TestCase;

/** When the kept same_row_as columns are forgotten: only for PostgreSQL's undefined column of such a column, and only once they are kept. */
final class TextConfigCacheMutationTest extends TestCase
{
    private Connection $connection;
    private PostgresEngine $engine;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->engine = new PostgresEngine($this->connection);
        $this->tearDown();
        $this->connection->execute('CREATE TABLE tcc_customer (id bigint PRIMARY KEY, name text NOT NULL)');
        $this->connection->execute('CREATE TABLE tcc_address (id serial PRIMARY KEY, customer_id bigint NOT NULL, line text, city text)');
        $this->connection->execute('CREATE INDEX ON tcc_address (customer_id)');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fuzzphony_tcc, fuzzphony_tcc__next, fuzzphony_tcc__changes, fuzzphony_tcc__vocab, fuzzphony_tcc__values, tcc_address, tcc_customer CASCADE');
    }

    private function index(): IndexDefinition
    {
        $index = IndexDefinition::builder('tcc')->fromTable('tcc_customer')
            ->field('name', 'A', fuzzy: true)
            ->field('address', 'C', many: ['from' => 'tcc_address', 'key' => 'customer_id', 'column' => 'line', 'rank' => 'best'])
            ->filter('city', 'string', many: ['from' => 'tcc_address', 'key' => 'customer_id', 'column' => 'city', 'same_row_as' => 'address'])
            ->sync('manual')->build();
        $fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$index]));
        $fuzzphony->schema()->apply($this->connection);

        return $index;
    }

    private function caches(): TextConfigCache
    {
        $caches = new \ReflectionProperty($this->engine, 'caches')->getValue($this->engine);
        self::assertInstanceOf(TextConfigCache::class, $caches);

        return $caches;
    }

    private static function undefinedColumn(string $message, string $state = '42703'): \PDOException
    {
        $e = new \PDOException($message);
        new \ReflectionProperty(\Exception::class, 'code')->setValue($e, $state);

        return $e;
    }

    public function testNothingIsForgottenForATableWhoseColumnsAreNotKept(): void
    {
        $index = $this->index();

        self::assertFalse($this->caches()->forgetSameRow($index, self::undefinedColumn('column v.fr_city does not exist')));
    }

    public function testTheKeptColumnsGoOnlyForTheUndefinedColumnOfASameRowFilter(): void
    {
        $index = $this->index();
        $caches = $this->caches();
        self::assertSame(['city' => 'address'], $caches->sameRow($index, ['city' => 'address']));

        self::assertFalse($caches->forgetSameRow($index, self::undefinedColumn('column v.other does not exist')), 'the right state, another column');
        self::assertFalse($caches->forgetSameRow($index, new \RuntimeException('column v.fr_city does not exist')), 'the right words, no state');
        self::assertFalse($caches->forgetSameRow($index, self::undefinedColumn('column v.fr_city does not exist', '42P01')), 'the right words, another state');
        self::assertTrue($caches->forgetSameRow($index, new \RuntimeException('search failed', 0, self::undefinedColumn('column v.fr_city does not exist'))));
        self::assertFalse($caches->forgetSameRow($index, self::undefinedColumn('column v.fr_city does not exist')), 'forgotten once');
    }
}
