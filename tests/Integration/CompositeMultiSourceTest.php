<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\ReindexOptions;
use Fuzzphony\Core\Sync\Worker;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A multi-source index with a source identified by several columns (`line:10|2`) next to a single-id source (`order:7`): the stored
 * key, the kind, the typed parts of a hit, the refresh by key, paging by tuple, pruning, with(), kinds(), a federated search and the
 * sync of every mode (the composite source gets the per-index triggers of a composite index).
 */
final class CompositeMultiSourceTest extends TestCase
{
    private const array INDEXES = ['cms_site', 'cms_solo'];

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
        $this->connection->execute('CREATE TABLE fz_cms_order (id bigint PRIMARY KEY, title text NOT NULL)');
        $this->connection->execute('CREATE TABLE fz_cms_line (order_id bigint NOT NULL, line_no integer NOT NULL, label text NOT NULL, PRIMARY KEY (order_id, line_no))');
        $this->connection->execute('CREATE TABLE fz_cms_tag (order_id bigint NOT NULL, line_no integer NOT NULL, tag text NOT NULL)');
        $this->connection->execute("INSERT INTO fz_cms_order VALUES (7, 'Widget order'), (8, 'Gadget order')");
        $this->connection->execute("INSERT INTO fz_cms_line VALUES (10, 1, 'blue widget'), (10, 2, 'red widget'), (11, 1, 'green gadget')");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cms_order, fz_cms_line, fz_cms_tag CASCADE');
        foreach (self::INDEXES as $name) {
            $this->connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s, fuzzphony_%1$s__next, fuzzphony_%1$s__changes, fuzzphony_%1$s__vocab CASCADE', $name));
        }
        if ($this->connection->fetchValue("SELECT to_regclass('fuzzphony_queue') IS NOT NULL") === true) {
            $this->connection->execute("DELETE FROM fuzzphony_queue WHERE index_name LIKE 'cms_%'");
        }
    }

    private function install(string $sync = 'manual', TriggerLevel $level = TriggerLevel::Statement): void
    {
        $this->sync = $sync;
        $site = IndexDefinition::builder('cms_site')
            ->source('order', 'SELECT id, title, NULL::text AS tags FROM fz_cms_order', watch: ['fz_cms_order' => 'SELECT :id'], returnable: ['title'])
            ->source(
                'line',
                'SELECT l.order_id, l.line_no, l.label AS title, (SELECT string_agg(t.tag, \' \' ORDER BY t.tag) FROM fz_cms_tag AS t WHERE t.order_id = l.order_id AND t.line_no = l.line_no) AS tags FROM fz_cms_line AS l',
                watch: [
                    'fz_cms_line' => ['ids' => 'SELECT :order_id, :line_no', 'key' => ['order_id', 'line_no']],
                    'fz_cms_tag' => ['ids' => 'SELECT :order_id, :line_no', 'key' => ['order_id', 'line_no']],
                ],
                idType: 'int',
                idColumn: ['order_id', 'line_no'],
                returnable: ['title', 'line_no'],
            )
            ->field('title', 'A')->field('tags', 'B')
            ->language('english')->sync($sync)->triggerLevel($level)
            ->build();
        $solo = IndexDefinition::builder('cms_solo')->fromTable('fz_cms_order')->field('title', 'A')->language('english')->sync('manual')->build();
        $this->fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$site, $solo]));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('cms_site');
        $this->fuzzphony->reindex('cms_solo');
    }

    private function settle(): void
    {
        if ($this->sync === 'queue') {
            new Worker($this->engine)->runOnce([$this->fuzzphony->definition('cms_site')]);
        }
    }

    /** @return list<int|string> */
    private function ids(string $query): array
    {
        $ids = $this->fuzzphony->in('cms_site')->query($query)->limit(50)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();
        sort($ids);

        return $ids;
    }

    /** @return list<string> */
    private function stored(): array
    {
        return array_map(static fn(array $r): string => Coerce::str($r['id']) . ' ' . Coerce::str($r['kind']) . ' ' . Coerce::str($r['src_id']), $this->connection->fetchAll('SELECT id, kind, src_id FROM fuzzphony_cms_site ORDER BY id'));
    }

    public function testTheDoctorCountsTheWatchColumnsOfACompositeSourceByItsName(): void
    {
        $site = IndexDefinition::builder('cms_site')
            ->source('order', 'SELECT id, title, NULL::text AS tags FROM fz_cms_order', watch: ['fz_cms_order' => 'SELECT :id'], returnable: ['title'])
            ->source(
                'line',
                'SELECT l.order_id, l.line_no, l.label AS title, NULL::text AS tags FROM fz_cms_line AS l',
                watch: ['fz_cms_line' => ['ids' => 'SELECT l.order_id FROM fz_cms_line AS l WHERE l.order_id = :order_id AND l.line_no = :line_no', 'key' => ['order_id', 'line_no']]],
                idType: 'int',
                idColumn: ['order_id', 'line_no'],
                returnable: ['title', 'line_no'],
            )
            ->field('title', 'A')->field('tags', 'B')->language('english')->sync('queue')->build();
        $this->fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$site]));
        $this->fuzzphony->schema()->apply($this->connection);

        $messages = array_map(
            static fn(Check $c): string => $c->name . ': ' . $c->message,
            array_values(array_filter($this->fuzzphony->inspect('cms_site')->checks, static fn(Check $c): bool => str_starts_with($c->name, 'Source "line": Watch on'))),
        );

        self::assertCount(1, $messages);
        self::assertStringStartsWith('Source "line": Watch on fz_cms_line: the watch query returns 1 column(s) but a document id has 2 (order_id, line_no)', $messages[0]);
    }

    public function testTheStoredKeyIsTheKindAndTheCanonicalKey(): void
    {
        $this->install();

        self::assertSame(['line:10|1 line 10|1', 'line:10|2 line 10|2', 'line:11|1 line 11|1', 'order:7 order 7', 'order:8 order 8'], $this->stored());
    }

    public function testAHitCarriesItsKindKeyAndParts(): void
    {
        $this->install();
        $hits = $this->fuzzphony->in('cms_site')->query('blue')->get()->hits;

        self::assertCount(1, $hits);
        self::assertSame(['line', '10|1', ['order_id' => 10, 'line_no' => 1]], [$hits[0]->kind, $hits[0]->id, $hits[0]->idParts]);
        $order = $this->fuzzphony->in('cms_site')->query('widget order')->get()->hits[0];
        self::assertSame(['order', 7, null], [$order->kind, $order->id, $order->idParts], 'a single-id source keeps its typed id and no parts');
        self::assertArrayNotHasKey('idParts', $order->toArray());
    }

    public function testKindsLimitsTheSearchToOneSource(): void
    {
        $this->install();

        self::assertSame(['10|1', '10|2'], $this->sortedIds($this->fuzzphony->in('cms_site')->query('widget')->kinds('line')->get()->ids()));
        self::assertSame([7], $this->fuzzphony->in('cms_site')->query('widget')->kinds('order')->get()->ids());
    }

    public function testWithReadsEachSourceRowByItsOwnKey(): void
    {
        $this->install();
        $data = [];
        foreach ($this->fuzzphony->in('cms_site')->query('widget')->with('title', 'line_no')->get()->hits as $hit) {
            $data[$hit->kind . ':' . $hit->id] = $hit->data;
        }
        ksort($data);

        self::assertSame([
            'line:10|1' => ['title' => 'blue widget', 'line_no' => 1],
            'line:10|2' => ['title' => 'red widget', 'line_no' => 2],
            'order:7' => ['title' => 'Widget order', 'line_no' => null],
        ], $data);
    }

    public function testAFederatedSearchMergesTheCompositeHits(): void
    {
        $this->install();
        $result = $this->fuzzphony->federated()->index('cms_site')->index('cms_solo')->query('widget')->get();
        $keys = array_map(static fn($h): string => $h->index . '/' . $h->kind . ':' . $h->id, $result->hits);
        sort($keys);

        self::assertSame(['cms_site/line:10|1', 'cms_site/line:10|2', 'cms_site/order:7', 'cms_solo/cms_solo:7'], $keys);
    }

    public function testARefreshByKeyIsCanonicalisedAndABadKeyIsRefusedWithoutItsValue(): void
    {
        $this->install();
        $this->connection->execute("UPDATE fz_cms_line SET label = 'yellow widget' WHERE order_id = 10 AND line_no = 2");
        $this->connection->execute("UPDATE fz_cms_order SET title = 'Yellow order' WHERE id = 8");

        self::assertSame(2, $this->fuzzphony->refresh('cms_site', ['line:10|2', 'order:8']));
        self::assertSame(['10|2', 8], $this->ids('yellow'));
        foreach (['line:010|2', 'line:10', 'line:10|2|3', 'line:x|2'] as $bad) {
            try {
                $this->fuzzphony->refresh('cms_site', [$bad]);
                self::fail('InvalidArgument expected');
            } catch (InvalidArgument $e) {
                self::assertStringNotContainsString(substr($bad, 5), $e->getMessage());
            }
        }
        // a single-column source: an id its type cannot take is refused before PostgreSQL fails the whole batch on the cast
        foreach (['order:abc', 'order:10|2', 'order:9223372036854775808', 'order:'] as $bad) {
            try {
                $this->fuzzphony->refresh('cms_site', ['order:8', $bad]);
                self::fail('InvalidArgument expected');
            } catch (InvalidArgument $e) {
                self::assertStringNotContainsString(substr($bad, 6) === '' ? '<none>' : substr($bad, 6), $e->getMessage());
            }
        }
        self::assertSame(1, $this->fuzzphony->refresh('cms_site', ['order:8', 'order:008', 'order: -0', 'nosuch:abc']), 'a spelling PostgreSQL casts still passes (it finds no other document); an unknown kind matches nothing');
        $this->expectException(InvalidArgument::class);
        $this->fuzzphony->refresh('cms_site', [['order_id' => 10, 'line_no' => 2]]);
    }

    public function testAReindexPagesThroughEverySourceAndResumesInsideTheCompositeOne(): void
    {
        $this->install();
        $this->connection->execute("INSERT INTO fz_cms_line SELECT 20 + n / 3, n % 3, 'bulk item' FROM generate_series(0, 40) AS n");
        $batches = [];
        $this->fuzzphony->reindex('cms_site', new ReindexOptions(batchSize: 4, onBatch: static function (int $written, int|string $after) use (&$batches): void {
            $batches[] = $after;
        }));

        self::assertSame(46, Coerce::int($this->connection->fetchValue('SELECT count(*) FROM fuzzphony_cms_site')));
        self::assertContains('line:20|2', $batches, 'the cursor of the composite source is its stored key');

        $this->connection->execute('DELETE FROM fuzzphony_cms_site WHERE src_id LIKE \'3_|%\'');
        $this->fuzzphony->reindex('cms_site', new ReindexOptions(batchSize: 4, resumeAfter: 'line:29|2'));
        self::assertSame(46, Coerce::int($this->connection->fetchValue('SELECT count(*) FROM fuzzphony_cms_site')), 'resumed after a composite key');
    }

    public function testAReindexPrunesTheDocumentOfARowThatIsGone(): void
    {
        $this->install();
        $this->connection->execute('DELETE FROM fz_cms_line WHERE order_id = 11');
        $this->connection->execute('DELETE FROM fz_cms_order WHERE id = 8');
        $this->fuzzphony->reindex('cms_site', new ReindexOptions(inPlace: true));

        self::assertSame(['line:10|1 line 10|1', 'line:10|2 line 10|2', 'order:7 order 7'], $this->stored());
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
    public function testTheTriggersFollowEveryChangeOfBothSources(string $sync, TriggerLevel $level): void
    {
        $this->install($sync, $level);
        $problems = array_filter($this->fuzzphony->inspect('cms_site')->problems(), static fn(Check $c): bool => stripos($c->name . $c->message, 'trigger') !== false || stripos($c->name, 'watch') !== false);
        self::assertSame([], array_map(static fn(Check $c): string => $c->name . ': ' . $c->message, array_values($problems)), 'the doctor finds every sync trigger');

        $this->connection->execute("INSERT INTO fz_cms_line VALUES (12, 3, 'purple gizmo')");
        $this->settle();
        self::assertSame(['12|3'], $this->ids('purple'), 'an insert');

        $this->connection->execute("UPDATE fz_cms_line SET line_no = 4 WHERE order_id = 12");
        $this->settle();
        self::assertSame(['12|4'], $this->ids('purple'), 'a key part that changes');

        $this->connection->execute("INSERT INTO fz_cms_tag VALUES (10, 1, 'sparkly')");
        $this->settle();
        self::assertSame(['10|1'], $this->ids('sparkly'), 'a joined table watched by a composite key');

        $this->connection->execute("UPDATE fz_cms_order SET title = 'Shiny order' WHERE id = 7");
        $this->settle();
        self::assertSame([7], $this->ids('shiny'), 'the single-id source follows too');

        $this->connection->execute('DELETE FROM fz_cms_line WHERE order_id = 12');
        $this->settle();
        self::assertSame([], $this->ids('purple'), 'a delete');

        $this->connection->execute('TRUNCATE fz_cms_line CASCADE');
        $this->settle();
        $this->settle();
        self::assertSame(['order:7 order 7', 'order:8 order 8'], $this->stored(), 'a TRUNCATE empties that source only');
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<int|string>
     */
    private function sortedIds(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
