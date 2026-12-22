<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Conformance\EngineConformanceTestCase;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;

/** The exact wording of doctor checks that the broader inspector tests only match loosely. */
final class PostgresInspectorMutationTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_pim_doc, fz_pim_brand CASCADE');
        $this->connection->execute('DROP TABLE IF EXISTS fuzzphony_pim_docs, fuzzphony_pim_docs__next, fuzzphony_pim_docs__changes, fuzzphony_pim_docs__vocab CASCADE');
    }

    /** @return list<Check> */
    private function inspect(IndexDefinition $index): array
    {
        $fz = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $fz->schema()->apply($this->connection);

        return array_values($fz->inspect($index->name, new InspectOptions())->checks);
    }

    /** @param list<Check> $checks */
    private static function named(array $checks, string $name): Check
    {
        $found = array_values(array_filter($checks, static fn(Check $c): bool => $c->name === $name));
        self::assertCount(1, $found, $name);

        return $found[0];
    }

    private function compositeIndex(): IndexDefinition
    {
        return IndexDefinition::builder('pim_docs')->fromTable('fz_pim_brand', ['tenant', 'no'])->idType(['tenant' => 'string', 'no' => 'int'])->field('title', 'A')->sync('manual')->build();
    }

    public function testTheChineseAnalyzerChecksItsOwnFunctions(): void
    {
        $this->connection->execute('CREATE TABLE fz_pim_doc (id integer PRIMARY KEY, title text NOT NULL)');
        $checks = $this->inspect(IndexDefinition::builder('pim_docs')->fromTable('fz_pim_doc')->field('title', 'A', analyzer: 'cjk_zh')->language('simple')->sync('manual')->build());

        self::assertEquals(Check::ok('CJK fold function (cjk_zh)', '"public"."fuzzphony_cjk_fold_zh"(text)'), self::named($checks, 'CJK fold function (cjk_zh)'));
        self::assertEquals(Check::ok('CJK tokens function (cjk_zh)', '"public"."fuzzphony_cjk_tokens_zh"(text)'), self::named($checks, 'CJK tokens function (cjk_zh)'));
        self::assertEquals(Check::ok('CJK normaliser function', '"public"."fuzzphony_norm_cjk"(text)'), self::named($checks, 'CJK normaliser function'));
    }

    public function testAUniqueKeyInAnotherColumnOrderIsNamedAsSuch(): void
    {
        $this->connection->execute('CREATE TABLE fz_pim_brand (tenant text NOT NULL, no integer NOT NULL, other text, title text)');
        $this->connection->execute('CREATE UNIQUE INDEX ON fz_pim_brand (no, tenant)');
        $this->connection->execute('CREATE UNIQUE INDEX ON fz_pim_brand (no, other)');

        self::assertEquals(
            Check::warning('Source key', 'a unique key on (tenant,no) exists, but not in the id\'s column order: keyset paging of a reindex scans the table; declare the id in the key\'s order or add the index.', 'CREATE UNIQUE INDEX CONCURRENTLY ON "fz_pim_brand" ("tenant", "no");'),
            self::named($this->inspect($this->compositeIndex()), 'Source key'),
        );
    }

    public function testAUniqueKeyOnOtherColumnsIsNoKeyOfTheId(): void
    {
        $this->connection->execute('CREATE TABLE fz_pim_brand (tenant text NOT NULL, no integer NOT NULL, other text, title text)');
        $this->connection->execute('CREATE UNIQUE INDEX ON fz_pim_brand (no, other)');

        self::assertEquals(
            Check::warning('Source key', '(tenant,no) is not a primary or unique key: refreshes will scan the table and duplicate ids are ambiguous.', 'CREATE UNIQUE INDEX CONCURRENTLY ON "fz_pim_brand" ("tenant", "no");'),
            self::named($this->inspect($this->compositeIndex()), 'Source key'),
        );
    }

    public function testAStaleLinkageTrigramIndexIsNamedAndItsDropIsGiven(): void
    {
        $this->connection->execute('CREATE TABLE fz_pim_doc (id integer PRIMARY KEY, title text NOT NULL)');
        $index = IndexDefinition::builder('pim_docs')->fromTable('fz_pim_doc')->field('title', 'A')->sync('manual')->build();
        $this->inspect($index);
        $this->connection->execute('CREATE INDEX fuzzphony_pim_docs_link_fz_deadbeef ON fuzzphony_pim_docs (id)');

        self::assertEquals(
            Check::warning('Index fuzzphony_pim_docs_link_fz_deadbeef', 'STALE (a linkage trigram index no profile asks for; it costs every write)', 'DROP INDEX CONCURRENTLY "public"."fuzzphony_pim_docs_link_fz_deadbeef"; or run "bin/console fuzzphony:schema --apply" (with linkage configured)'),
            self::named($this->inspect($index), 'Index fuzzphony_pim_docs_link_fz_deadbeef'),
        );
    }

    public function testAHealthySharedChangeLogAndQueueSayNothingAboutSkippedOrFailingRows(): void
    {
        PostgresTestCase::createFixtures($this->connection, EngineConformanceTestCase::fixtureRows());
        $index = Indexes::products('queue');
        $fz = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $fz->schema()->apply($this->connection);
        $checks = array_values($fz->inspect('products', new InspectOptions())->checks);

        self::assertEquals(Check::ok('Shared change log', '2 watch(es) registered'), self::named($checks, 'Shared change log'));
        self::assertEquals(Check::ok('Sync queue', '0 items waiting'), self::named($checks, 'Sync queue'));
    }

    public function testASchemaWithoutTheFailureCountersStillReportsAnOkLogAndQueue(): void
    {
        PostgresTestCase::createFixtures($this->connection, EngineConformanceTestCase::fixtureRows());
        $fz = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([Indexes::products('queue')]));
        $fz->schema()->apply($this->connection);

        try {
            $this->connection->execute('ALTER TABLE fuzzphony_watches DROP COLUMN bad_rows, DROP COLUMN bad_at');
            $this->connection->execute('ALTER TABLE fuzzphony_queue DROP COLUMN attempts, DROP COLUMN last_error, DROP COLUMN failed_at');
            $checks = array_values($fz->inspect('products', new InspectOptions())->checks);
        } finally {
            $fz->schema()->apply($this->connection);
        }

        self::assertEquals(Check::ok('Shared change log', '2 watch(es) registered'), self::named($checks, 'Shared change log'));
        self::assertEquals(Check::ok('Sync queue', '0 items waiting'), self::named($checks, 'Sync queue'));
    }

    public function testAWatchedTableThatIsGoneIsNamedOnce(): void
    {
        PostgresTestCase::createFixtures($this->connection, EngineConformanceTestCase::fixtureRows());
        $index = IndexDefinition::builder('products')
            ->fromQuery('SELECT p.id, p.name FROM fz_product p')
            ->watch('fz_product')
            ->watch('fz_brand', 'SELECT id FROM fz_product WHERE brand_id = :id')
            ->watch('fz_brand', 'SELECT id FROM fz_product WHERE brand_id = :id AND in_stock')
            ->field('name', 'A')
            ->sync('queue')->build();
        $fz = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $fz->schema()->apply($this->connection);
        $this->connection->execute('DROP TABLE fz_brand CASCADE');

        $check = self::named(array_values($fz->inspect('products', new InspectOptions())->checks), 'Shared change log');

        self::assertSame('The watched table fz_brand does not exist or is not on the search path: the drain of "products" fails on every run and its changes never reach the queue.', $check->message);
    }
}
