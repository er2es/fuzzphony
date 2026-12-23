<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\Worker;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Sql\Sql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A change must reach the index whatever else runs at the same moment: another writer of the same document, a worker that takes the
 * document from the queue before the writer commits, a drain while a worker splits a failing batch, a restore into another cluster.
 */
final class SyncRaceTest extends TestCase
{
    private Connection $connection;
    private PostgresEngine $engine;
    private Fuzzphony $fuzzphony;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->engine = new PostgresEngine($this->connection);
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_sr_doc (id integer PRIMARY KEY, name text NOT NULL)');
        $this->connection->execute('CREATE TABLE fz_sr_tag (id integer PRIMARY KEY, doc_id integer NOT NULL, tag text NOT NULL)');
        $this->connection->execute("INSERT INTO fz_sr_doc VALUES (1, 'first'), (2, 'second'), (3, 'third')");
        $this->connection->execute("INSERT INTO fz_sr_tag VALUES (1, 1, 'red'), (2, 1, 'blue')");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_sr_doc, fz_sr_tag, fuzzphony_sr_a, fuzzphony_sr_b, fuzzphony_sr_a__vocab, fuzzphony_sr_b__vocab CASCADE');
        foreach (['fuzzphony_queue', 'fuzzphony_watches', 'fuzzphony_watch_log'] as $table) {
            if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $table]) === true) {
                $this->connection->execute(sprintf('DELETE FROM %s WHERE %s', $table, $table === 'fuzzphony_watch_log' ? "tbl LIKE '%fz_sr_%'" : "index_name IN ('sr_a', 'sr_b')"));
            }
        }
    }

    private function index(string $name = 'sr_a', string $sync = 'queue', string $level = 'statement'): IndexDefinition
    {
        return IndexDefinition::builder($name)
            ->fromQuery("SELECT d.id, d.name, (SELECT string_agg(t.tag, ' ' ORDER BY t.id) FROM fz_sr_tag AS t WHERE t.doc_id = d.id) AS tags FROM fz_sr_doc AS d")
            ->field('name', 'A')->field('tags', 'B')
            ->watch('fz_sr_doc', 'SELECT :id')->watch('fz_sr_tag', 'SELECT doc_id FROM fz_sr_tag WHERE id = :id')
            ->sync($sync)->triggerLevel($level)->build();
    }

    /** The document id is (region, id): its triggers write the queue directly. */
    private function compositeIndex(): IndexDefinition
    {
        return IndexDefinition::builder('sr_a')
            ->fromQuery("SELECT 'eu'::text AS region, d.id, d.name FROM fz_sr_doc AS d", ['region', 'id'])->idType(['region' => 'string', 'id' => 'int'])
            ->field('name', 'A')->watch('fz_sr_doc', "SELECT 'eu', :id::integer")->build();
    }

    private function install(IndexDefinition ...$indexes): void
    {
        $this->fuzzphony = new Fuzzphony($this->engine, new IndexRegistry(array_values($indexes)));
        $this->fuzzphony->schema()->apply($this->connection);
        foreach ($indexes as $index) {
            $this->fuzzphony->reindex($index->name);
        }
    }

    private function work(IndexDefinition $index): int
    {
        return new Worker($this->engine)->runOnce([$index]);
    }

    private function hits(string $query, string $index = 'sr_a'): int
    {
        return $this->fuzzphony->in($index)->query($query)->get()->total;
    }

    private static function second(): \PDO
    {
        return new \PDO(PostgresTestCase::dsn(), null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public function testTwoWritersOfOneDocumentBothReachTheIndexInTriggerSync(): void
    {
        $this->install($this->index(sync: 'trigger'));

        $first = self::second();
        $first->beginTransaction();
        $first->exec("INSERT INTO fz_sr_tag VALUES (3, 1, 'crimson')");

        // another row of the same document: its refresh waits for the first writer's. An INSERT, because it refreshes once (an UPDATE
        // does it for the new and for the old keys, and the second time already sees the first writer's row)
        $env = PostgresTestCase::childEnv();
        $env['FZ_SQL'] = "INSERT INTO fz_sr_tag VALUES (4, 1, 'turquoise')";
        $second = new Process([PHP_BINARY, __DIR__ . '/Hardening/concurrent-child.php', 'sql', 'trigger', 'public'], null, $env);
        $second->start();
        $blocked = false;
        for ($until = microtime(true) + 20; !$blocked && $second->isRunning() && microtime(true) < $until; usleep(20000)) {
            $blocked = $this->connection->fetchValue("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND query LIKE '%turquoise%')") === true;
        }
        $first->commit();
        $second->wait();

        self::assertTrue($blocked, 'the second writer waited for the first: ' . $second->getOutput() . $second->getErrorOutput());
        self::assertSame(1, $this->hits('turquoise'));
        self::assertSame(1, $this->hits('crimson'), 'the change that committed first is not overwritten by what the second writer had read before');
    }

    /** @return iterable<string, array{string}> */
    public static function directTriggers(): iterable
    {
        yield 'a composite id' => ['composite'];
        yield 'row-level triggers' => ['row'];
    }

    #[DataProvider('directTriggers')]
    public function testAChangeOfAnAlreadyQueuedDocumentIsNotLostWhenAWorkerRunsBeforeItCommits(string $kind): void
    {
        $index = $kind === 'composite' ? $this->compositeIndex() : $this->index(level: 'row');
        $this->install($index);
        $this->connection->execute("UPDATE fz_sr_doc SET name = 'queued' WHERE id = 1");

        $writer = self::second();
        $writer->beginTransaction();
        $writer->exec("UPDATE fz_sr_doc SET name = 'lateword' WHERE id = 1");
        $this->work($index);
        $writer->commit();
        $this->work($index);

        self::assertSame(1, $this->hits('lateword'));
    }

    public function testARowLevelStatementThatQueuesADocumentTwiceIsAccepted(): void
    {
        $index = IndexDefinition::builder('sr_a')->fromTable('fz_sr_doc')->field('name', 'A')
            ->watch('fz_sr_tag', 'SELECT doc_id FROM fz_sr_tag WHERE doc_id = (SELECT t.doc_id FROM fz_sr_tag AS t WHERE t.id = :id)')
            ->sync('queue')->triggerLevel('row')->build();
        $this->install($index);

        $this->connection->execute("UPDATE fz_sr_tag SET tag = 'green' WHERE id = 1"); // the watch query returns document 1 twice

        self::assertSame(1, Coerce::int($this->connection->fetchValue("SELECT count(*) FROM fuzzphony_queue WHERE index_name = 'sr_a'")));
    }

    public function testAChangeDrainedWhileAnotherWorkerSplitsAFailingBatchIsNotLost(): void
    {
        $index = IndexDefinition::builder('sr_a')
            ->fromQuery("SELECT d.id, d.name, CASE WHEN d.name = 'bad' THEN (1 / (length(d.name) - 3))::text END AS extra FROM fz_sr_doc AS d")
            ->field('name', 'A')->field('extra', 'B')->watch('fz_sr_doc', 'SELECT :id')->build();
        $this->install($index);
        $this->connection->execute("UPDATE fz_sr_doc SET name = 'bad' WHERE id = 2");
        $this->connection->execute("UPDATE fz_sr_doc SET name = 'queued' WHERE id = 1");

        $writer = self::second();
        $writer->beginTransaction();
        $writer->exec("UPDATE fz_sr_doc SET name = 'lateword' WHERE id = 1");
        $other = PostgresTestCase::connect();
        $other->execute("SET lock_timeout = '300ms'");
        $alone = $drained = false;
        $refresh = static function (string $sql, array $params) use (&$alone): null {
            $alone = ($params['ids'] ?? null) === Sql::arrayLiteral(['1']);

            return null;
        };
        // the splitting worker has refreshed document 1 (without the open change); now the change commits and another worker drains the log
        $spy = new InterceptingConnection($this->connection, fetchValue: $refresh, execute: static function (string $sql) use ($writer, $other, $index, &$alone, &$drained): void {
            if ($sql !== 'RELEASE SAVEPOINT fz_split' || !$alone || $drained) {
                return;
            }
            $writer->commit();
            try {
                PostgresTestCase::drain($other, $index);
            } catch (\Throwable) {
                // it waits for the worker that has the document: its next cycle reads the log again
            }
            $drained = true;
        });
        new Worker(new PostgresEngine($spy))->runOnce([$index]);
        self::assertTrue($drained);

        $this->work($index);
        self::assertSame(1, $this->hits('lateword'));
        self::assertSame(
            [['doc_id' => '2', 'attempts' => 1, 'error' => true, 'failed' => true]],
            $this->connection->fetchAll("SELECT doc_id, attempts, last_error IS NOT NULL AS error, failed_at IS NOT NULL AS failed FROM fuzzphony_queue WHERE index_name = 'sr_a'"),
            'the document that fails on its own stays queued with its failure',
        );
    }

    public function testAnIndexRestoredIntoAClusterWithLowerTransactionIdsGoesOnSyncing(): void
    {
        [$a, $b] = [$this->index('sr_a'), $this->index('sr_b')];
        $this->install($a, $b);
        $this->connection->execute("UPDATE fz_sr_doc SET name = 'pendingword' WHERE id = 1"); // logged, not drained yet: the dump carries it

        // pg_dump keeps the stored transaction ids, the new cluster starts its own from the beginning
        $this->connection->execute("UPDATE fuzzphony_watches SET cur_xid = cur_xid + 1000000000 WHERE index_name IN ('sr_a', 'sr_b')");
        $this->connection->execute("UPDATE fuzzphony_watch_log SET xid = xid + 1000000000 WHERE tbl LIKE '%fz_sr_%'");
        $this->connection->execute("UPDATE fz_sr_doc SET name = 'freshword' WHERE id = 2");
        $queue = array_values(array_filter($this->fuzzphony->inspect('sr_a')->checks, static fn(Check $c): bool => $c->name === 'Sync queue'))[0];
        self::assertStringStartsWith('2 items waiting', $queue->message);

        $this->work($a);
        $this->work($b);

        foreach (['sr_a', 'sr_b'] as $name) {
            self::assertSame(1, $this->hits('freshword', $name), $name . ': a change after the restore');
            self::assertSame(1, $this->hits('pendingword', $name), $name . ': a change the dump carried');
        }
        self::assertSame(0, Coerce::int($this->connection->fetchValue("SELECT count(*) FROM fuzzphony_watch_log WHERE tbl LIKE '%fz_sr_%'")), 'read by both: pruned');
        self::assertSame(0, $this->work($a), 'the position is of this cluster again');
    }
}
