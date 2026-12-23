<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\Worker;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Wizard\PostgresIntrospector;
use Fuzzphony\Tests\Conformance\EngineConformanceTestCase;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;

/**
 * Every Fuzzphony object in a schema that is on nobody's search_path: nothing may rely on the
 * search_path to find the sidecar table, the queue, the functions or the text configuration.
 * The fixtures (fz_product, fz_brand) stay in public, like an application's tables.
 */
final class DedicatedSchemaTest extends TestCase
{
    private const string SCHEMA = 'fuzzphony_s';
    private const string OTHER = 'fuzzphony_o';

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        PostgresTestCase::createFixtures($this->connection, EngineConformanceTestCase::fixtureRows());
        $this->connection->execute('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ', ' . self::OTHER . ' CASCADE');
        $this->connection->execute('SET search_path TO public');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->execute('RESET search_path');
        $this->connection->execute('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ', ' . self::OTHER . ' CASCADE');
    }

    public function testEveryObjectLivesInTheConfiguredSchema(): void
    {
        $this->fuzzphony('queue');

        foreach (['fuzzphony_products', 'fuzzphony_queue', 'fuzzphony_meta'] as $table) {
            self::assertNotNull($this->connection->fetchValue(sprintf("SELECT to_regclass('%s.%s')", self::SCHEMA, $table)), $table);
            self::assertNull($this->connection->fetchValue(sprintf("SELECT to_regclass('public.%s')", $table)), $table . ' must not be created in public');
        }
        $functions = array_map(Coerce::str(...), array_column($this->connection->fetchAll(
            'SELECT p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = :schema ORDER BY 1',
            ['schema' => self::SCHEMA],
        ), 'proname'));
        self::assertSame(['fuzzphony_drain_products', 'fuzzphony_norm', 'fuzzphony_refresh_products', 'fuzzphony_refresh_products__next', 'fuzzphony_track_products', 'fuzzphony_watch__fz_brand_e21f3cf4', 'fuzzphony_watch__fz_product_bfb5b0f8', 'fuzzphony_watch_install'], $functions);
        self::assertTrue((bool) $this->connection->fetchValue(
            "SELECT EXISTS (SELECT 1 FROM pg_ts_config c JOIN pg_namespace n ON n.oid = c.cfgnamespace WHERE c.cfgname = 'fuzzphony_english' AND n.nspname = :schema)",
            ['schema' => self::SCHEMA],
        ));
    }

    public function testSearchNeedsNeitherSchemaOnTheSearchPath(): void
    {
        $fuzzphony = $this->fuzzphony('manual');
        $this->connection->execute('SET search_path TO pg_catalog');

        self::assertContains(1, $fuzzphony->in('products')->query('mouse')->get()->ids(), 'exact full-text match');
        $fuzzy = $fuzzphony->in('products')->query('headphnoes')->get();
        self::assertTrue($fuzzy->usedFuzzy);
        self::assertSame(3, $fuzzy->hits[0]->id ?? null, 'typo-tolerant (trigram) match');
        $relaxed = $fuzzphony->in('products')->query('wireless mouse offfice')->get();
        self::assertSame([1], $relaxed->ids());
        self::assertSame(5, $fuzzphony->in('products')->get()->total, 'browsing');
    }

    public function testQueueAndTruncateSyncWorkFromASessionThatSeesNeitherSchema(): void
    {
        $fuzzphony = $this->fuzzphony('queue');
        $index = $fuzzphony->registry()->get('products');
        $engine = $fuzzphony->engine();

        $this->connection->execute("UPDATE fz_brand SET name = 'Logitech G' WHERE id = 1"); // products 1 and 4
        $this->connection->execute('SET search_path TO pg_catalog');
        self::assertSame(1, $engine->queueSize($index), 'one pending change (brand 1, logged once: its key did not change); the drain turns it into two products');
        self::assertSame(2, new Worker($engine)->runOnce([$index]));
        self::assertEqualsCanonicalizing([1, 4], $fuzzphony->in('products')->query('brand:"logitech g"')->thresholds(['typo' => ['mode' => 'never']])->get()->ids());

        $this->connection->execute('TRUNCATE public.fz_product');
        // a rebuild job reads the source like a reindex: the source tables must be visible, Fuzzphony's schema need not be
        $this->connection->execute('SET search_path TO public');
        self::assertSame(1, new Worker($engine)->runOnce([$index]));
        self::assertSame(0, $fuzzphony->in('products')->get()->total);
        self::assertNull($this->connection->fetchValue("SELECT to_regclass('public.fuzzphony_products')"), 'the rebuild was built in the configured schema, not on the search_path');
    }

    public function testTriggerSyncCallsTheQualifiedRefreshFunction(): void
    {
        $fuzzphony = $this->fuzzphony('trigger');

        $this->connection->execute('SET search_path TO pg_catalog');
        $this->connection->execute("UPDATE public.fz_brand SET name = 'Zebra' WHERE id = 1");

        self::assertEqualsCanonicalizing([1, 4], $fuzzphony->in('products')->query('zebra')->thresholds(['typo' => ['mode' => 'never']])->get()->ids());
    }

    public function testDropRemovesTheIndexFromTheSchema(): void
    {
        $fuzzphony = $this->fuzzphony('queue');
        $this->connection->execute("UPDATE fz_brand SET name = 'Queued' WHERE id = 1");

        $fuzzphony->engine()->dropSchema($fuzzphony->registry()->get('products'))->apply($this->connection);

        self::assertNull($this->connection->fetchValue(sprintf("SELECT to_regclass('%s.fuzzphony_products')", self::SCHEMA)));
        self::assertSame(0, Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s.fuzzphony_queue', self::SCHEMA))));
        self::assertSame(0, Coerce::int($this->connection->fetchValue("SELECT count(*) FROM pg_trigger WHERE tgname LIKE 'fuzzphony\\_sync\\_products%'")));
    }

    /** Two applications on one database: a table has a trigger name only once, so the second one took over the trigger of the first. */
    public function testAnotherSchemaWatchesTheSameTable(): void
    {
        $here = $this->fuzzphony('queue');
        $there = $this->fuzzphony('queue', self::OTHER);
        $here->schema()->apply($this->connection); // again: neither takes the trigger back
        $problems = static fn(Fuzzphony $one): array => array_map(static fn(Check $c): string => $c->name . ': ' . $c->message, $one->inspect('products')->problems());
        $found = static function (Fuzzphony $one, string $word): array {
            new Worker($one->engine())->runOnce([$one->registry()->get('products')]);

            return $one->in('products')->query($word)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();
        };
        foreach (['Zebra', 'Giraffe'] as $name) {
            $this->connection->execute("UPDATE fz_brand SET name = '" . $name . "' WHERE id = 1");
            self::assertEqualsCanonicalizing([1, 4], $found($here, $name));
            self::assertEqualsCanonicalizing([1, 4], $found($there, $name));
        }
        self::assertSame([[], []], [$problems($here), $problems($there)]);

        // the state an earlier version has left behind: a trigger of that name, and it calls the function of the other schema
        $this->connection->execute(sprintf('CREATE OR REPLACE TRIGGER fuzzphony_watch__fz_brand_e21f3cf4__upd AFTER UPDATE ON fz_brand REFERENCING OLD TABLE AS fz_old NEW TABLE AS fz_new FOR EACH STATEMENT EXECUTE FUNCTION %s.fuzzphony_watch__fz_brand_e21f3cf4()', self::OTHER));
        self::assertSame(['Sync trigger on fz_brand: missing fuzzphony_watch__fz_brand_e21f3cf4__upd: changes to this table are not indexed'], $problems($here));
        $here->schema()->apply($this->connection);
        self::assertSame([[], []], [$problems($here), $problems($there)]);

        $there->engine()->dropSchema($there->registry()->get('products'))->apply($this->connection);
        $this->connection->execute("UPDATE fz_brand SET name = 'Leopard' WHERE id = 1");
        self::assertEqualsCanonicalizing([1, 4], $found($here, 'Leopard'));
        self::assertSame(1, Coerce::int($this->connection->fetchValue("SELECT count(*) FROM pg_trigger WHERE tgrelid = 'fz_brand'::regclass AND tgname LIKE '%\\_\\_upd'")));
    }

    public function testTheDoctorFindsEverythingInTheSchema(): void
    {
        $report = $this->fuzzphony('queue')->inspect('products');

        self::assertSame([], array_map(static fn(Check $c): string => $c->name . ': ' . $c->message, $report->problems()));
    }

    public function testTheWizardDoesNotOfferTablesFromFuzzphonysSchema(): void
    {
        $this->fuzzphony('manual');
        $this->connection->execute(sprintf('CREATE TABLE %s.not_ours (id int)', self::SCHEMA));

        $hidden = array_column(new PostgresIntrospector($this->connection, self::SCHEMA)->tables(), 'table');
        $visible = array_column(new PostgresIntrospector($this->connection)->tables(), 'table');

        self::assertContains('fz_product', $hidden);
        self::assertNotContains(self::SCHEMA . '.not_ours', $hidden);
        self::assertContains(self::SCHEMA . '.not_ours', $visible, 'without the setting only fuzzphony_* tables are hidden');
    }

    public function testATextConfigurationWithTheSameNameInPublicDoesNotCount(): void
    {
        $fuzzphony = $this->fuzzphony('manual');
        new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([Indexes::products('manual')]))->schema()->apply($this->connection); // "public"."fuzzphony_english" exists too
        $this->connection->execute(sprintf('DROP TEXT SEARCH CONFIGURATION %s.fuzzphony_english CASCADE', self::SCHEMA));

        $checks = array_column($fuzzphony->inspect('products')->problems(), null, 'name');

        self::assertSame('"fuzzphony_s"."fuzzphony_english" is missing.', $checks['Text search configuration']->message);
    }

    public function testARepairedConfigurationWithTheSameNameInPublicDoesNotHideA030OneInTheSchema(): void
    {
        $fuzzphony = $this->fuzzphony('manual');
        // the 0.3.0 mapping in Fuzzphony's schema: unaccent straight in front of the stem dictionary
        $this->connection->execute(sprintf('ALTER TEXT SEARCH CONFIGURATION %s.fuzzphony_english ALTER MAPPING FOR hword, hword_part, word WITH public.unaccent, english_stem', self::SCHEMA));
        new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([Indexes::products('manual')]))->schema()->apply($this->connection); // a correct "public"."fuzzphony_english"

        $checks = array_column($fuzzphony->inspect('products')->problems(), null, 'name');

        self::assertStringStartsWith('"fuzzphony_s"."fuzzphony_english" keeps accented stop words', $checks['Text search configuration']->message);
    }

    private function fuzzphony(string $sync, string $schema = self::SCHEMA): Fuzzphony
    {
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection, schema: $schema), new IndexRegistry([Indexes::products($sync)]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex('products');

        return $fuzzphony;
    }
}
