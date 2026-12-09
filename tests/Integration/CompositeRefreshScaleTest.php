<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\TestCase;

/**
 * A refresh of a big batch on a composite id stays linear in the batch: the refresh function finds the documents by their canonical
 * keys (no `fz_id = ANY(p_ids)` filter, which searches the whole array for every document in the generic plan PL/pgSQL settles on)
 * and anti-joins the orphans on the source's key columns (no nested loop over the batch's documents). The plan is forced generic,
 * as it is from the sixth call on; the bound is loose (a quadratic plan is ten times slower and more at this size), so only the
 * shape is held, not a speed.
 */
final class CompositeRefreshScaleTest extends TestCase
{
    private const int ROWS = 4000;

    private Connection $connection;
    private Fuzzphony $fuzzphony;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_crs_comp (tenant_id integer NOT NULL, order_no text NOT NULL, title text NOT NULL, PRIMARY KEY (tenant_id, order_no))');
        $this->connection->execute('CREATE TABLE fz_crs_single (id bigint PRIMARY KEY, title text NOT NULL)');
        $this->connection->execute(sprintf("INSERT INTO fz_crs_comp SELECT 1 + g %% 7, 'O-' || g, 'order ' || g FROM generate_series(1, %d) g", self::ROWS));
        $this->connection->execute(sprintf("INSERT INTO fz_crs_single SELECT g, 'order ' || g FROM generate_series(1, %d) g", self::ROWS));
        $this->connection->execute('ANALYZE fz_crs_comp, fz_crs_single');
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([
            IndexDefinition::builder('crs_comp')->fromTable('fz_crs_comp', ['tenant_id', 'order_no'])->idType(['tenant_id' => 'int', 'order_no' => 'string'])->field('title', 'A')->build(),
            IndexDefinition::builder('crs_single')->fromTable('fz_crs_single')->field('title', 'A')->build(),
        ]));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('crs_comp');
        $this->fuzzphony->reindex('crs_single');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->execute('RESET plan_cache_mode');
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_crs_comp, fz_crs_single CASCADE');
        foreach (['crs_comp', 'crs_single'] as $index) {
            $this->connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s, fuzzphony_%1$s__next, fuzzphony_%1$s__changes, fuzzphony_%1$s__vocab CASCADE', $index));
        }
    }

    public function testABigBatchOfCompositeKeysRefreshesInLinearTime(): void
    {
        $composite = [];
        $single = [];
        for ($g = 1; $g <= self::ROWS; ++$g) {
            $composite[] = (1 + $g % 7) . '|O-' . $g;
            $single[] = $g;
        }
        $this->connection->execute("DELETE FROM fz_crs_comp WHERE order_no IN ('O-10', 'O-20', 'O-30')");
        $this->connection->execute('DELETE FROM fz_crs_single WHERE id IN (10, 20, 30)');
        $this->connection->execute('SET plan_cache_mode = force_generic_plan');

        $start = hrtime(true);
        $written = $this->fuzzphony->refresh('crs_single', $single);
        $singleTime = hrtime(true) - $start;
        $start = hrtime(true);
        $writtenComposite = $this->fuzzphony->refresh('crs_comp', $composite);
        $compositeTime = hrtime(true) - $start;

        self::assertSame(self::ROWS - 3, $written);
        self::assertSame(self::ROWS - 3, $writtenComposite);
        self::assertSame(self::ROWS - 3, Coerce::int($this->connection->fetchValue('SELECT count(*) FROM fuzzphony_crs_comp')), 'the orphans are gone');
        self::assertSame(0, Coerce::int($this->connection->fetchValue("SELECT count(*) FROM fuzzphony_crs_comp WHERE id IN ('4|O-10', '7|O-20', '3|O-30')")));
        self::assertLessThan(
            5 * $singleTime + 300_000_000,
            $compositeTime,
            sprintf('composite %.0f ms, single-column %.0f ms', $compositeTime / 1e6, $singleTime / 1e6),
        );
    }
}
