<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchGuard;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\Worker;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Several values per document on an index identified by several columns (the orders of a tenant and their lines): the child rows pair
 * with the id parts by position (`many.key: [tenant_id, order_no]`), the tie-breaker is several columns, and a many field, a `rank: best`
 * field and a many filter (facets) follow every change of the child tables in every sync mode.
 */
final class CompositeManyValuesTest extends TestCase
{
    private Connection $connection;
    private PostgresEngine $engine;
    private Fuzzphony $fuzzphony;
    private string $sync = 'manual';

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->engine = new PostgresEngine($this->connection);
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_cmv_orders (tenant_id integer NOT NULL, order_no text NOT NULL, title text NOT NULL, PRIMARY KEY (tenant_id, order_no))');
        $this->connection->execute('CREATE TABLE fz_cmv_line (tenant_id integer NOT NULL, order_no text NOT NULL, line_no integer NOT NULL, description text, sku text, PRIMARY KEY (tenant_id, order_no, line_no))');
        $this->connection->execute('CREATE TABLE fz_cmv_note (id serial PRIMARY KEY, tenant_id integer NOT NULL, order_no text NOT NULL, body text NOT NULL)');
        $this->connection->execute('CREATE INDEX ON fz_cmv_note (tenant_id, order_no)');
        $this->connection->execute("INSERT INTO fz_cmv_orders VALUES (1, 'A|1', 'First order'), (1, 'A', 'Second order'), (2, 'A|1', 'Other tenant order')");
        $this->connection->execute("INSERT INTO fz_cmv_line VALUES (1, 'A|1', 1, 'blue widget', 'W-1'), (1, 'A|1', 2, 'red gadget', 'G-1'), (1, 'A', 1, 'green widget', 'W-1'), (2, 'A|1', 1, 'yellow gizmo', 'Z-9')");
        $this->connection->execute("INSERT INTO fz_cmv_note (tenant_id, order_no, body) VALUES (1, 'A|1', 'deliver to the back door'), (2, 'A|1', 'call before delivery')");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cmv_orders, fz_cmv_line, fz_cmv_note CASCADE');
        $this->connection->execute('DROP TABLE IF EXISTS fuzzphony_cmv_orders, fuzzphony_cmv_orders__next, fuzzphony_cmv_orders__changes, fuzzphony_cmv_orders__vocab, fuzzphony_cmv_orders__values CASCADE');
        if ($this->connection->fetchValue("SELECT to_regclass('fuzzphony_queue') IS NOT NULL") === true) {
            $this->connection->execute("DELETE FROM fuzzphony_queue WHERE index_name = 'cmv_orders'");
        }
    }

    private function install(string $sync = 'manual', TriggerLevel $level = TriggerLevel::Statement, ?SearchGate $gate = null): void
    {
        $this->sync = $sync;
        // the example of the composite-key spec (§2.3), with a rank: best field and a many filter next to it
        $orders = IndexDefinition::builder('cmv_orders')
            ->fromTable('fz_cmv_orders', ['tenant_id', 'order_no'])->idType(['tenant_id' => 'int', 'order_no' => 'string'])
            ->field('title', 'A')
            ->field('lines', 'B', many: ['from' => 'fz_cmv_line', 'key' => ['tenant_id', 'order_no'], 'column' => 'description', 'id' => ['tenant_id', 'order_no', 'line_no']])
            ->field('notes', 'C', many: ['from' => 'fz_cmv_note', 'key' => ['tenant_id', 'order_no'], 'column' => 'body', 'rank' => 'best'])
            ->filter('sku', 'string', many: ['from' => 'fz_cmv_line', 'key' => ['tenant_id', 'order_no'], 'column' => 'sku', 'id' => ['tenant_id', 'order_no', 'line_no']])
            ->watch('fz_cmv_line', 'SELECT :tenant_id, :order_no', ['tenant_id', 'order_no', 'line_no'], columns: ['description', 'sku'])
            ->returnable('title', 'lines')
            ->language('english')->sync($sync)->triggerLevel($level)
            ->build();
        $this->fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$orders]), $gate);
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('cmv_orders');
    }

    private function settle(): void
    {
        if ($this->sync === 'queue') {
            (new Worker($this->engine))->runOnce([$this->fuzzphony->definition('cmv_orders')]);
        }
    }

    /** @return list<int|string> */
    private function ids(string $query): array
    {
        $ids = $this->fuzzphony->in('cmv_orders')->query($query)->limit(50)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();
        sort($ids);

        return $ids;
    }

    public function testTheValuesOfEachDocumentAreItsOwnChildRows(): void
    {
        $this->install();

        self::assertSame(['1|A', '1|A%7C1'], $this->ids('widget'), 'the lookalike orders A|1 and A keep their own lines');
        self::assertSame(['1|A%7C1'], $this->ids('gadget'));
        self::assertSame(['2|A%7C1'], $this->ids('gizmo'), 'the same order number of another tenant');
        self::assertSame(['1|A%7C1'], $this->ids('door'), 'a rank: best field');
        self::assertSame([
            '1|A lines 0 green widget',
            '1|A%7C1 lines 0 blue widget',
            '1|A%7C1 lines 1 red gadget',
            '1|A%7C1 notes 0 deliver to the back door',
            '2|A%7C1 lines 0 yellow gizmo',
            '2|A%7C1 notes 0 call before delivery',
        ], $this->valuesRows());
    }

    public function testTheDoctorWantsAnIndexThatStartsWithEveryKeyColumn(): void
    {
        $this->install();
        $warned = fn(): bool => array_filter(
            $this->fuzzphony->inspect('cmv_orders')->checks,
            static fn(Check $c): bool => str_contains($c->message, 'child table "fz_cmv_note" has no index'),
        ) !== [];

        self::assertFalse($warned(), '(tenant_id, order_no)');
        $this->connection->execute('DROP INDEX fz_cmv_note_tenant_id_order_no_idx');
        $this->connection->execute('CREATE INDEX fz_cmv_note_t ON fz_cmv_note (tenant_id)');
        $this->connection->execute('CREATE INDEX fz_cmv_note_ti ON fz_cmv_note (tenant_id) INCLUDE (order_no)');
        $this->connection->execute('CREATE INDEX fz_cmv_note_tb ON fz_cmv_note (tenant_id, body, order_no)');
        self::assertTrue($warned(), 'only some key columns lead, or another column comes between them, or one is an INCLUDE column');
        $this->connection->execute('CREATE INDEX fz_cmv_note_ot ON fz_cmv_note (order_no, tenant_id, body)');
        self::assertFalse($warned(), 'every key column leads, in another order');
    }

    public function testAManyFilterNarrowsAndCountsItsFacetOncePerDocument(): void
    {
        $this->install();
        $result = $this->fuzzphony->in('cmv_orders')->query('widget OR gadget OR gizmo')->facets('sku')->get();
        $counts = [];
        foreach ($result->facets['sku'] as $value) {
            $counts[(string) $value->value] = $value->count;
        }
        ksort($counts);

        self::assertSame(['G-1' => 1, 'W-1' => 2, 'Z-9' => 1], $counts);
        self::assertSame(['1|A', '1|A%7C1'], $this->sorted($this->fuzzphony->in('cmv_orders')->where('sku', 'W-1')->get()->ids()));
    }

    public function testWithReturnsTheValuesOfTheDocument(): void
    {
        $this->install();
        $hit = $this->fuzzphony->in('cmv_orders')->query('gadget')->with('lines')->get()->hits[0];

        self::assertSame(['tenant_id' => 1, 'order_no' => 'A|1'], $hit->idParts);
        self::assertSame(['lines' => ['blue widget', 'red gadget']], $hit->data);
    }

    public function testTheHighlightAndTheMatchesReadTheValueThatMatched(): void
    {
        $this->install();
        $hit = $this->fuzzphony->in('cmv_orders')->query('gadget')->highlight('lines')->explainMatches()->get()->hits[0];
        $door = $this->fuzzphony->in('cmv_orders')->query('door')->highlight('notes')->get()->hits[0];

        self::assertStringContainsString('gadget', $hit->highlights['lines'] ?? '');
        self::assertStringNotContainsString('widget', $hit->highlights['lines'] ?? '', 'the value that matched, not the joined text');
        self::assertSame(['lines'], array_values(array_unique(array_column($hit->matches ?? [], 'field'))));
        self::assertStringContainsString('door', $door->highlights['notes'] ?? '');
    }

    public function testAViewerWithoutTheManyFieldNeitherFindsNorReadsIt(): void
    {
        $gate = new SearchGate(guards: [new class implements SearchGuard {
            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                return $actor->user === 'boss' ? Access::all() : Access::only(['title']);
            }
        }]);
        $this->install(gate: $gate);
        $ada = new Actor(user: 'ada');

        self::assertSame([], $this->fuzzphony->in('cmv_orders')->query('gadget')->asActor($ada)->thresholds(['typo' => ['mode' => 'never']])->get()->ids());
        self::assertSame(['1|A%7C1'], $this->fuzzphony->in('cmv_orders')->query('gadget')->asActor(new Actor(user: 'boss'))->get()->ids());
        self::assertSame(['1|A', '1|A%7C1'], $this->sorted($this->fuzzphony->in('cmv_orders')->query('order')->asActor($ada)->where('sku', 'W-1')->get()->ids()), 'the filter still narrows');
        $this->expectException(InvalidQuery::class);
        $this->fuzzphony->in('cmv_orders')->query('first')->asActor($ada)->with('lines')->get();
    }

    /** @return iterable<string, array{string, TriggerLevel}> */
    public static function modes(): iterable
    {
        foreach (['trigger', 'queue'] as $sync) {
            foreach (TriggerLevel::cases() as $level) {
                yield sprintf('%s sync, %s level', $sync, $level->value) => [$sync, $level];
            }
        }
    }

    #[DataProvider('modes')]
    public function testTheValuesFollowEveryChangeOfTheChildTables(string $sync, TriggerLevel $level): void
    {
        $this->install($sync, $level);
        $problems = array_filter($this->fuzzphony->inspect('cmv_orders')->problems(), static fn(Check $c): bool => preg_match('/values|watch|trigger/i', $c->name . $c->message) === 1);
        self::assertSame([], array_map(static fn(Check $c): string => $c->name . ': ' . $c->message, array_values($problems)), 'the doctor reads the child tables by their composite key');

        $this->connection->execute("INSERT INTO fz_cmv_line VALUES (1, 'A', 9, 'purple sprocket', 'S-5')");
        $this->settle();
        self::assertSame(['1|A'], $this->ids('sprocket'), 'a new child row');
        self::assertSame(['1|A'], $this->sorted($this->fuzzphony->in('cmv_orders')->where('sku', 'S-5')->get()->ids()));

        $this->connection->execute("UPDATE fz_cmv_line SET order_no = 'A|1' WHERE tenant_id = 1 AND order_no = 'A' AND line_no = 9");
        $this->settle();
        self::assertSame(['1|A%7C1'], $this->ids('sprocket'), 'a child row that moves to another document refreshes both');

        $this->connection->execute("INSERT INTO fz_cmv_note (tenant_id, order_no, body) VALUES (1, 'A', 'fragile parcel')");
        $this->settle();
        self::assertSame(['1|A'], $this->ids('fragile'), 'the rank: best field');

        $this->connection->execute("DELETE FROM fz_cmv_line WHERE description = 'purple sprocket'");
        $this->settle();
        self::assertSame([], $this->ids('sprocket'), 'a deleted child row');
        self::assertSame(['1|A lines 0 green widget', '1|A notes 0 fragile parcel'], array_values(array_filter($this->valuesRows(), static fn(string $r): bool => str_starts_with($r, '1|A '))));
    }

    /** @return list<string> the values table as `<doc> <field> <ord> <value>` */
    private function valuesRows(): array
    {
        return array_map(
            static fn(array $r): string => implode(' ', [Coerce::str($r['doc']), Coerce::str($r['field']), Coerce::str($r['ord']), Coerce::str($r['v'])]),
            $this->connection->fetchAll('SELECT doc, field, ord, v FROM fuzzphony_cmv_orders__values ORDER BY doc, field, ord'),
        );
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<int|string>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
