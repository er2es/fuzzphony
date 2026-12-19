<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\ReindexOptions;
use Fuzzphony\Core\Sync\Worker;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Conformance\EngineConformanceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** TRUNCATE fires no DELETE trigger; the dedicated TRUNCATE trigger must keep the sidecar right. */
final class TruncateSyncTest extends TestCase
{
    private Connection $connection;
    private PostgresEngine $engine;

    #[\Override]
    protected function tearDown(): void
    {
        // PHPUnit keeps every test object, so its connection would live on: a transaction left open there holds the cluster's xmin horizon
        // and the next test's drain finds the change log not yet drainable (an empty queue right after a TRUNCATE).
        if ($this->connection->inTransaction()) {
            $this->connection->execute('ROLLBACK');
        }
        unset($this->engine, $this->connection);
        gc_collect_cycles();
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->engine = new PostgresEngine($this->connection);
        PostgresTestCase::createFixtures($this->connection, EngineConformanceTestCase::fixtureRows());
        $this->connection->execute('DROP TABLE IF EXISTS fz_note, fz_hidden, fuzzphony_items, fuzzphony_noted, fuzzphony_inherited, fuzzphony_items__next, fuzzphony_items__changes, fuzzphony_noted__next, fuzzphony_noted__changes, fuzzphony_inherited__next, fuzzphony_inherited__changes, inh_child, inh_parent CASCADE');
        // no foreign keys: each table can be truncated on its own
        $this->connection->execute('CREATE TABLE fz_note (id bigint PRIMARY KEY, product_id bigint NOT NULL, note text NOT NULL)');
        $this->connection->execute('CREATE TABLE fz_hidden (product_id bigint PRIMARY KEY)');
        $this->connection->execute("INSERT INTO fz_note VALUES (1, 1, 'fragile'), (2, 3, 'fragile'), (3, 4, 'refurbished')");
        $this->connection->execute('INSERT INTO fz_hidden VALUES (5)');
    }

    /** @return iterable<string, array{string, TriggerLevel}> */
    public static function modes(): iterable
    {
        foreach (['queue', 'trigger'] as $sync) {
            foreach (TriggerLevel::cases() as $level) {
                yield sprintf('%s sync, %s level', $sync, $level->value) => [$sync, $level];
            }
        }
    }

    #[DataProvider('modes')]
    public function testTruncatingTheSourceTableEmptiesTheIndex(string $sync, TriggerLevel $level): void
    {
        $index = IndexDefinition::builder('items')->fromTable('fz_product')->field('name', 'A')->sync($sync)->triggerLevel($level)->build();
        $fuzzphony = $this->install($index);
        $this->connection->execute("INSERT INTO fz_product VALUES (6, 'Trackball', 'Ergonomic trackball', 1, 5990, true, 3, now())");
        $this->connection->execute("INSERT INTO fuzzphony_queue (index_name, doc_id) VALUES ('another_index', '1')");
        self::assertSame($sync === 'queue' ? 1 : 0, $this->engine->queueSize($index));
        self::assertSame($sync === 'queue' ? 5 : 6, $this->rows('fuzzphony_items'));

        $this->connection->execute('TRUNCATE fz_product CASCADE');
        PostgresTestCase::drain($this->connection, $index); // queue sync at statement level: the worker's drain acts on the logged TRUNCATE

        self::assertSame(0, $this->rows('fuzzphony_items'), 'the index follows the emptied source');
        self::assertSame(0, $this->engine->queueSize($index), 'nothing left to process for this index');
        self::assertSame(1, $this->rows('fuzzphony_queue'), "other indexes' queued items are kept");
        self::assertSame([], $fuzzphony->in('items')->query('mouse')->get()->ids());

        // ordinary changes still sync afterwards
        $this->connection->execute("INSERT INTO fz_product VALUES (7, 'Wireless keyboard', 'Quiet keys', 1, 4990, true, 2, now())");
        $this->converge($index);
        self::assertSame([7], $fuzzphony->in('items')->query('keyboard')->get()->ids());
    }

    #[DataProvider('modes')]
    public function testTruncatingAJoinedTableResyncsEveryDocument(string $sync, TriggerLevel $level): void
    {
        $index = $this->notedIndex($sync, $level);
        $fuzzphony = $this->install($index);
        $search = static fn(string $text): array => $fuzzphony->in('noted')->query($text)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();
        self::assertEqualsCanonicalizing([1, 3], $search('fragile'));

        $this->connection->execute('TRUNCATE fz_note');

        if ($sync === 'queue') {
            self::assertSame(['*'], $this->queued($index), 'one rebuild job instead of every document id');
            self::assertSame(1, $this->engine->queueSize($index));
            $check = array_find($fuzzphony->inspect('noted')->checks, static fn(Check $c): bool => $c->name === 'Sync queue') ?? self::fail('no queue check');
            self::assertSame('1 item waiting, one of them a full rebuild (queued by a TRUNCATE)', $check->message);
            $backlog = array_find($fuzzphony->inspect('noted', new InspectOptions(maxQueueBacklog: 0))->checks, static fn(Check $c): bool => $c->name === 'Sync queue') ?? self::fail('no queue check');
            self::assertSame(CheckStatus::Warning, $backlog->status);
            self::assertMatchesRegularExpression('/^1 item waiting, one of them a full rebuild \(queued by a TRUNCATE\), oldest \d+s: the worker is not running or cannot drain/', $backlog->message);
            self::assertEqualsCanonicalizing([1, 3], $search('fragile'), 'nothing changes before the worker runs');
            self::assertSame(1, $this->converge($index));
            self::assertFalse($this->engine->rebuildRequested($index));
        }
        self::assertSame([], $search('fragile'));
        self::assertSame([], $search('refurbished'));
        self::assertSame(4, $this->rows('fuzzphony_noted'));
    }

    #[DataProvider('modes')]
    public function testTruncateAlsoPicksUpDocumentsTheSourceOnlyReturnsNow(string $sync, TriggerLevel $level): void
    {
        $index = $this->notedIndex($sync, $level);
        $fuzzphony = $this->install($index);
        self::assertSame(4, $this->rows('fuzzphony_noted'), 'product 5 is hidden');

        $this->connection->execute('TRUNCATE fz_hidden');
        if ($sync === 'queue') {
            self::assertSame(['*'], $this->queued($index));
        }
        $this->converge($index);

        self::assertSame([5], $fuzzphony->in('noted')->query('torch')->get()->ids());
    }

    #[DataProvider('modes')]
    public function testInsertUpdateAndDeleteStillSync(string $sync, TriggerLevel $level): void
    {
        $index = $this->notedIndex($sync, $level);
        $fuzzphony = $this->install($index);
        $search = static fn(string $text): array => $fuzzphony->in('noted')->query($text)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();

        $this->connection->execute("INSERT INTO fz_note VALUES (4, 2, 'discontinued')");
        $this->connection->execute("UPDATE fz_note SET note = 'refurbished' WHERE id = 1");
        $this->connection->execute('DELETE FROM fz_note WHERE id = 3');
        $this->connection->execute("UPDATE fz_product SET name = 'Ergonomic vertical mouse' WHERE id = 2");
        $this->connection->execute('DELETE FROM fz_product WHERE id = 4');
        if ($sync === 'queue') {
            self::assertEqualsCanonicalizing(['1', '2', '4'], $this->queued($index), 'only the affected documents are queued');
        }
        $this->converge($index);

        self::assertSame([2], $search('discontinued'));
        self::assertSame([1], $search('refurbished'));
        self::assertSame([3], $search('fragile'));
        self::assertSame([2], $search('ergonomic'));
        self::assertSame(3, $this->rows('fuzzphony_noted'));
    }

    /** TRUNCATE ONLY on an inheritance parent fires its trigger, yet the source (SELECT * FROM parent) still returns the children. */
    #[DataProvider('modes')]
    public function testTruncateOnlyOnAnInheritanceParentKeepsTheChildDocuments(string $sync, TriggerLevel $level): void
    {
        $this->connection->execute('CREATE TABLE inh_parent (id bigint PRIMARY KEY, name text NOT NULL)');
        $this->connection->execute('CREATE TABLE inh_child () INHERITS (inh_parent)');
        $this->connection->execute("INSERT INTO inh_parent VALUES (1, 'parent row')");
        $this->connection->execute("INSERT INTO inh_child VALUES (2, 'child row'), (3, 'child row')");
        $index = IndexDefinition::builder('inherited')->fromTable('inh_parent')->field('name', 'A')->sync($sync)->triggerLevel($level)->build();
        $fuzzphony = $this->install($index);
        self::assertSame(3, $this->rows('fuzzphony_inherited'));

        $this->connection->execute('TRUNCATE ONLY inh_parent');

        self::assertSame(2, $this->rows('inh_parent'), 'the source still returns the child rows');
        if ($sync === 'queue') {
            self::assertSame(['*'], $this->queued($index), 'resynced, not wiped: one rebuild job');
            $this->converge($index);
        }
        self::assertSame(2, $this->rows('fuzzphony_inherited'), 'only the truncated parent row is gone');
        self::assertEqualsCanonicalizing([2, 3], $fuzzphony->in('inherited')->query('child')->get()->ids());
        self::assertSame([], $fuzzphony->in('inherited')->query('parent')->get()->ids());
    }

    /** A running queue worker holds its rows: TRUNCATE skips them instead of waiting (and possibly deadlocking). */
    public function testTruncatingTheSourceTableDoesNotWaitForQueueRowsAWorkerHolds(): void
    {
        $index = IndexDefinition::builder('items')->fromTable('fz_product')->field('name', 'A')->sync('queue')->triggerLevel(TriggerLevel::Statement)->build();
        $this->install($index);
        $this->connection->execute("INSERT INTO fz_product VALUES (6, 'Trackball', 'Ergonomic trackball', 1, 5990, true, 3, now())");
        $this->connection->execute("INSERT INTO fuzzphony_queue (index_name, doc_id) VALUES ('items', '7')");
        self::assertSame(2, $this->drained($index));

        $this->connection->execute('TRUNCATE fz_product CASCADE'); // the trigger only logs it: it never touches the queue
        // a worker that started after the TRUNCATE holds a queue row (its transaction is newer, so the drain reads the TRUNCATE)
        $worker = new \PDO(PostgresTestCase::dsn(), null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $worker->beginTransaction();
        $worker->exec("SELECT 1 FROM fuzzphony_queue WHERE index_name = 'items' AND doc_id = '6' FOR UPDATE");
        try {
            $this->connection->execute("SET lock_timeout = '1500ms'");
            PostgresTestCase::drain($this->connection, $index); // the drain skips the queue row the worker holds
        } finally {
            $worker->rollBack();
        }

        self::assertSame(0, $this->rows('fuzzphony_items'));
        self::assertSame(1, $this->engine->queueSize($index), 'only the row the worker holds is left; the worker refreshes it');
    }

    /** The own-table shortcut is only for the table source's own watch; a second watched table resyncs. */
    #[DataProvider('modes')]
    public function testTruncatingASecondWatchedTableOfATableSourceResyncsInsteadOfWiping(string $sync, TriggerLevel $level): void
    {
        $index = IndexDefinition::builder('items')
            ->fromTable('fz_product')
            ->field('name', 'A')
            ->watch('fz_product')
            ->watch('fz_note', 'SELECT :id', 'product_id')
            ->sync($sync)
            ->triggerLevel($level)
            ->build();
        $fuzzphony = $this->install($index);
        self::assertSame(5, $this->rows('fuzzphony_items'));

        $this->connection->execute('TRUNCATE fz_note');

        if ($sync === 'queue') {
            self::assertSame(['*'], $this->queued($index), 'one rebuild job, nothing deleted');
            $this->converge($index);
        }
        self::assertSame(5, $this->rows('fuzzphony_items'), 'the source still has all its rows');
        self::assertNotSame([], $fuzzphony->in('items')->query('mouse')->get()->ids());
    }

    public function testIdsQueuedBeforeTheJobAreStillProcessed(): void
    {
        $index = $this->notedIndex('queue', TriggerLevel::Statement);
        $fuzzphony = $this->install($index);
        $search = static fn(string $text): array => $fuzzphony->in('noted')->query($text)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();

        $this->connection->execute("UPDATE fz_note SET note = 'refurbished' WHERE id = 1"); // queues product 1
        $this->connection->execute('TRUNCATE fz_hidden'); // one job
        self::assertEqualsCanonicalizing(['1', '*'], $this->queued($index));

        self::assertSame(2, $this->converge($index), 'the rebuild, then id 1');
        self::assertSame(0, $this->engine->queueSize($index));
        self::assertEqualsCanonicalizing([1, 4], $search('refurbished'));
        self::assertSame([5], $search('torch'));
    }

    public function testATruncateDuringARebuildQueuesAnotherOne(): void
    {
        $index = $this->notedIndex('queue', TriggerLevel::Statement);
        $fuzzphony = $this->install($index);

        $fuzzphony->reindex('noted', new ReindexOptions(batchSize: 2, onBatch: function (): void {
            $this->connection->execute('TRUNCATE fz_hidden');
        }));

        self::assertTrue($this->engine->rebuildRequested($index), 'the running rebuild may have read the table before the TRUNCATE: the job stays');
        self::assertSame(1, $this->converge($index));
        self::assertFalse($this->engine->rebuildRequested($index));
        self::assertSame([5], $fuzzphony->in('noted')->query('torch')->get()->ids());
    }

    public function testAKilledRebuildKeepsTheJob(): void
    {
        $index = $this->notedIndex('queue', TriggerLevel::Statement);
        $this->install($index);
        $this->connection->execute('TRUNCATE fz_hidden');

        // another process starts the rebuild, writes a batch, and dies (SIGKILL, OOM, lost connection)
        $session = PostgresTestCase::connect();
        $pid = Coerce::int($session->fetchValue('SELECT pg_backend_pid()'));
        $killed = new PostgresEngine($session);
        self::assertTrue($killed->beginRebuild($index));
        $killed->refreshShadow($index, [1, 2]);
        self::assertTrue($this->engine->rebuildRequested($index), 'nothing is completed before the run succeeds');
        unset($killed, $session); // closes its session: the rebuild lock goes with it
        gc_collect_cycles();
        // The server releases a session lock only once its backend noticed the closed socket, a moment after
        // the client let go (on a slow runner that moment was longer than the next worker cycle): wait for it.
        for ($waited = 0; $waited < 100 && Coerce::int($this->connection->fetchValue('SELECT count(*) FROM pg_stat_activity WHERE pid = :pid', ['pid' => $pid])) > 0; ++$waited) {
            usleep(50_000);
        }
        self::assertSame(0, Coerce::int($this->connection->fetchValue('SELECT count(*) FROM pg_stat_activity WHERE pid = :pid', ['pid' => $pid])), 'the killed session is gone');

        self::assertSame(1, $this->converge($index), 'the next worker cycle runs the job');
        self::assertFalse($this->engine->rebuildRequested($index));
    }

    public function testAFailedReindexKeepsTheJob(): void
    {
        $index = $this->notedIndex('queue', TriggerLevel::Statement);
        $fuzzphony = $this->install($index);
        $this->connection->execute('TRUNCATE fz_hidden');

        foreach ([false, true] as $inPlace) {
            try {
                $fuzzphony->reindex('noted', new ReindexOptions(batchSize: 2, inPlace: $inPlace, onBatch: static function (): void {
                    throw new \RuntimeException('killed');
                }));
                self::fail('the failure reaches the caller');
            } catch (\RuntimeException $e) {
                self::assertSame('killed', $e->getMessage());
            }
            self::assertTrue($this->engine->rebuildRequested($index), $inPlace ? 'in place' : 'next to the live index');
        }
    }

    public function testAFullInPlaceReindexCompletesTheJobUnlessATruncateCameDuringIt(): void
    {
        $index = $this->notedIndex('queue', TriggerLevel::Statement);
        $fuzzphony = $this->install($index);
        $this->connection->execute('TRUNCATE fz_hidden');

        $fuzzphony->reindex('noted', new ReindexOptions(inPlace: true));
        self::assertFalse($this->engine->rebuildRequested($index));
        self::assertSame([5], $fuzzphony->in('noted')->query('torch')->get()->ids());

        $this->connection->execute('TRUNCATE fz_hidden');
        $fuzzphony->reindex('noted', new ReindexOptions(batchSize: 2, inPlace: true, onBatch: function (): void {
            $this->connection->execute('TRUNCATE fz_note');
        }));
        self::assertTrue($this->engine->rebuildRequested($index), 'a TRUNCATE during the run moved the job on: it stays');
    }

    public function testAResumedOrUnprunedRunLeavesTheJobAlone(): void
    {
        $index = $this->notedIndex('queue', TriggerLevel::Statement);
        $fuzzphony = $this->install($index);
        $this->connection->execute('TRUNCATE fz_hidden');

        $fuzzphony->reindex('noted', new ReindexOptions(prune: false));
        $fuzzphony->reindex('noted', new ReindexOptions(resumeAfter: 0));
        self::assertTrue($this->engine->rebuildRequested($index), 'neither covers the documents a TRUNCATE left behind');
    }

    /** Joined table fz_note (LEFT JOIN) and an anti-join on fz_hidden, both watched. */
    private function notedIndex(string $sync, TriggerLevel $level): IndexDefinition
    {
        return IndexDefinition::builder('noted')
            ->fromQuery(<<<'SQL'
                SELECT p.id, p.name, n.note
                FROM fz_product p LEFT JOIN fz_note n ON n.product_id = p.id
                WHERE NOT EXISTS (SELECT 1 FROM fz_hidden h WHERE h.product_id = p.id)
                SQL)
            ->watch('fz_product')
            ->watch('fz_note', 'SELECT :id', 'product_id')
            ->watch('fz_hidden', 'SELECT :id', 'product_id')
            ->field('name', 'A')
            ->field('note', 'B')
            ->sync($sync)
            ->triggerLevel($level)
            ->build();
    }

    private function install(IndexDefinition $index): Fuzzphony
    {
        $fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$index]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex($index->name);

        return $fuzzphony;
    }

    private function drained(IndexDefinition $index): int
    {
        PostgresTestCase::drain($this->connection, $index);

        return $this->engine->queueSize($index);
    }

    private function converge(IndexDefinition $index): int
    {
        return new Worker($this->engine)->runOnce([$index]);
    }

    /** @return list<string> */
    private function queued(IndexDefinition $index): array
    {
        PostgresTestCase::drain($this->connection, $index); // the shared trigger logs; the queue rows exist after the drain

        return array_map(
            static fn(array $row): string => Coerce::str($row['doc_id']),
            $this->connection->fetchAll('SELECT doc_id FROM fuzzphony_queue WHERE index_name = :index', ['index' => $index->name]),
        );
    }

    private function rows(string $table): int
    {
        return Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM %s', $table)));
    }
}
