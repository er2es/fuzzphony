<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\Worker;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Grant;
use Fuzzphony\Engine\Postgres\Schema\GrantRole;
use Fuzzphony\Engine\Postgres\Schema\Grants;
use Fuzzphony\Engine\Postgres\Schema\Names;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The sync triggers of an index identified by several columns (sync "trigger" and "queue", row and statement level): a composite
 * self-watch, a joined table watched by a composite key, a single-key watch that returns both id parts, a key part that changes,
 * a NULL part, a bulk statement, a TRUNCATE, partitions, and a single-id index on the same table kept in sync by the shared trigger.
 */
final class CompositeIdSyncTest extends TestCase
{
    private const array INDEXES = ['cs_lines', 'cs_single', 'cs_invoices'];

    private Connection $connection;
    private PostgresEngine $engine;
    private Fuzzphony $fuzzphony;
    private string $sync = 'trigger';

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->engine = new PostgresEngine($this->connection);
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_cs_line (id bigserial PRIMARY KEY, tenant text, line_no integer NOT NULL, label text NOT NULL, UNIQUE (tenant, line_no))');
        $this->connection->execute('CREATE TABLE fz_cs_tag (tenant text NOT NULL, line_no integer NOT NULL, tag text NOT NULL)');
        $this->connection->execute('CREATE TABLE fz_cs_tenant (code text PRIMARY KEY, title text NOT NULL)');
        $this->connection->execute("INSERT INTO fz_cs_line (tenant, line_no, label) VALUES ('acme', 1, 'plain widget'), ('acme', 2, 'other widget')");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cs_line, fz_cs_tag, fz_cs_tenant, fz_cs_invoice CASCADE');
        foreach (self::INDEXES as $name) {
            $this->connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s, fuzzphony_%1$s__next, fuzzphony_%1$s__changes, fuzzphony_%1$s__vocab CASCADE', $name));
        }
        foreach (['fuzzphony_queue' => 'index_name', 'fuzzphony_watches' => 'index_name'] as $table => $column) {
            if ($this->connection->fetchValue('SELECT to_regclass(:t) IS NOT NULL', ['t' => $table]) === true) {
                $this->connection->execute(sprintf('DELETE FROM %s WHERE %s = ANY (CAST(:n AS text[]))', $table, $column), ['n' => '{' . implode(',', self::INDEXES) . '}']);
            }
        }
        if ($this->connection->fetchValue("SELECT to_regclass('fuzzphony_watch_log') IS NOT NULL") === true) {
            $this->connection->execute("DELETE FROM fuzzphony_watch_log WHERE tbl LIKE '%fz_cs_%'");
        }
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

    /** @return iterable<string, array{TriggerLevel}> */
    public static function levels(): iterable
    {
        foreach (TriggerLevel::cases() as $level) {
            yield $level->value . ' level' => [$level];
        }
    }

    private function install(string $sync, TriggerLevel $level, bool $singleAlike = false): void
    {
        $this->sync = $sync;
        $lines = IndexDefinition::builder('cs_lines')
            ->fromQuery(
                'SELECT l.tenant, l.line_no, l.label, t.title, (SELECT string_agg(g.tag, \' \' ORDER BY g.tag) FROM fz_cs_tag AS g WHERE g.tenant = l.tenant AND g.line_no = l.line_no) AS tags FROM fz_cs_line AS l LEFT JOIN fz_cs_tenant AS t ON t.code = l.tenant',
                ['tenant', 'line_no'],
            )
            ->idType(['tenant' => 'string', 'line_no' => 'int'])
            ->field('label', 'A')->field('tags', 'B')->field('title', 'C')->language('english')
            ->watch('fz_cs_line', 'SELECT :tenant, :line_no', ['tenant', 'line_no'], ['label'])
            ->watch('fz_cs_tag', 'SELECT :tenant, :line_no', ['tenant', 'line_no'])
            ->watch('fz_cs_tenant', 'SELECT tenant, line_no FROM fz_cs_line WHERE tenant = :id', 'code')
            ->sync($sync)->triggerLevel($level)->build();
        // the default sync of a single id (queue, statement level): the shared trigger on the same table
        $single = IndexDefinition::builder('cs_single')->fromTable('fz_cs_line')->field('label', 'A')->language('english')->build();
        if ($singleAlike) {
            $single = $single->withSync(SyncMode::from($sync))->withTriggerLevel($level);
        }
        $this->fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$lines, $single]));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('cs_lines');
        $this->fuzzphony->reindex('cs_single');
    }

    /** Queue mode: the worker runs (the single-id index always queues). */
    private function settle(): void
    {
        new Worker($this->engine)->runOnce(array_map($this->fuzzphony->definition(...), $this->sync === 'queue' ? ['cs_lines', 'cs_single'] : ['cs_single']));
    }

    /** @return list<int|string> */
    private function ids(string $query, string $index = 'cs_lines'): array
    {
        $ids = $this->fuzzphony->in($index)->query($query)->limit(50)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();
        sort($ids);

        return $ids;
    }

    private function documents(string $index = 'cs_lines'): int
    {
        return Coerce::int($this->connection->fetchValue(sprintf('SELECT count(*) FROM fuzzphony_%s', $index)));
    }

    #[DataProvider('modes')]
    public function testTheIndexFollowsEveryChangeOfTheWatchedTables(string $sync, TriggerLevel $level): void
    {
        $this->install($sync, $level);
        $triggers = array_filter($this->fuzzphony->inspect('cs_lines')->problems(), static fn(Check $c): bool => stripos($c->name . $c->message, 'trigger') !== false);
        self::assertSame([], array_map(static fn(Check $c): string => $c->name . ': ' . $c->message, array_values($triggers)), 'the doctor finds every sync trigger');

        $this->connection->execute("INSERT INTO fz_cs_line (tenant, line_no, label) VALUES ('a|b', 1, 'red widget')");
        $this->settle();
        self::assertSame(['a%7Cb|1'], $this->ids('red'), 'an insert');

        $this->connection->execute("UPDATE fz_cs_line SET label = 'blue widget' WHERE tenant = 'a|b'");
        $this->settle();
        self::assertSame(['a%7Cb|1'], $this->ids('blue'), 'an update of a field');
        self::assertSame([], $this->ids('red'));

        $this->connection->execute("UPDATE fz_cs_line SET line_no = 9 WHERE tenant = 'a|b'");
        $this->settle();
        self::assertSame(['a%7Cb|9'], $this->ids('blue'), 'a key part that changes: the old document goes, the new one comes');
        self::assertSame(3, $this->documents());

        $this->connection->execute("INSERT INTO fz_cs_tag VALUES ('a|b', 9, 'sparkly'), ('acme', 2, 'dusty')");
        $this->settle();
        self::assertSame(['a%7Cb|9'], $this->ids('sparkly'), 'a joined table watched by a composite key');
        self::assertSame(['acme|2'], $this->ids('dusty'));
        $this->connection->execute("UPDATE fz_cs_tag SET line_no = 1 WHERE tag = 'dusty'");
        $this->settle();
        self::assertSame(['acme|1'], $this->ids('dusty'), 'a watched row that moves to another document refreshes both');
        $this->connection->execute("DELETE FROM fz_cs_tag WHERE tag = 'sparkly'");
        $this->settle();
        self::assertSame([], $this->ids('sparkly'));

        $this->connection->execute("INSERT INTO fz_cs_tenant VALUES ('acme', 'Globex')");
        $this->settle();
        self::assertSame(['acme|1', 'acme|2'], $this->ids('globex'), 'a single-key watch returning both id parts');
        $this->connection->execute("UPDATE fz_cs_tenant SET title = 'Initech'");
        $this->settle();
        self::assertSame(['acme|1', 'acme|2'], $this->ids('initech'));

        $this->connection->execute("INSERT INTO fz_cs_line (tenant, line_no, label) VALUES (NULL, 5, 'orphan gadget')");
        $this->settle();
        self::assertSame([], $this->ids('orphan'), 'a row with a NULL key part is not a document');
        $this->connection->execute("UPDATE fz_cs_line SET tenant = '%' WHERE line_no = 5");
        $this->settle();
        self::assertSame(['%25|5'], $this->ids('orphan'), 'it becomes one once every part is set');

        $this->connection->execute("INSERT INTO fz_cs_line (tenant, line_no, label) SELECT 'bulk', n, 'bulk item' FROM generate_series(1, 300) AS n");
        $this->settle();
        $this->settle();
        self::assertSame(300, Coerce::int($this->connection->fetchValue("SELECT count(*) FROM fuzzphony_cs_lines WHERE id LIKE 'bulk|%'")), 'one statement writing many rows');
        $this->connection->execute("DELETE FROM fz_cs_line WHERE tenant = 'bulk' AND line_no > 1");
        $this->settle();
        self::assertSame(1, Coerce::int($this->connection->fetchValue("SELECT count(*) FROM fuzzphony_cs_lines WHERE id LIKE 'bulk|%'")));

        $this->connection->execute("DELETE FROM fz_cs_line WHERE tenant = 'a|b'");
        $this->settle();
        self::assertSame([], $this->ids('blue'), 'a delete');
        self::assertSame([], $this->ids('blue', 'cs_single'), 'the single-id index on the same table (shared trigger) follows too');
        self::assertSame(['acme|1', 'acme|2'], $this->ids('widget'));
        self::assertCount(2, $this->ids('widget', 'cs_single'));

        $this->connection->execute('TRUNCATE fz_cs_line');
        $this->settle();
        self::assertSame(0, $this->documents(), 'a TRUNCATE of the source table empties the index');
    }

    #[DataProvider('levels')]
    public function testTheQueuedKeyIsTheKeyPhpEncodes(TriggerLevel $level): void
    {
        $this->install('queue', $level);
        $rows = [['a|b', 1], ['%', 2], ['%7C', 3], ['%25', 3], ['é', 4], ["e\u{301}", 4], ['😀', 5], ['', 6], ['|', 7], ['x%7Cy|z', -8]];
        foreach ($rows as [$tenant, $no]) {
            $this->connection->execute("INSERT INTO fz_cs_line (tenant, line_no, label) VALUES (:t, :n, 'corpus widget')", ['t' => $tenant, 'n' => $no]);
        }
        $expected = array_map(static fn(array $r): string => CompositeKey::encode([$r[0], (string) $r[1]]), $rows);
        sort($expected, SORT_STRING);

        $queued = array_map(static fn(array $r): string => Coerce::str($r['doc_id']), $this->connection->fetchAll("SELECT doc_id FROM fuzzphony_queue WHERE index_name = 'cs_lines' ORDER BY doc_id COLLATE \"C\""));
        self::assertSame($expected, $queued);

        $this->settle();
        $stored = array_map(static fn(array $r): string => Coerce::str($r['id']), $this->connection->fetchAll("SELECT id FROM fuzzphony_cs_lines WHERE id NOT LIKE 'acme|%' ORDER BY id"));
        self::assertSame($expected, $stored);
        foreach ($expected as $key) {
            self::assertSame(CompositeKey::encode(CompositeKey::decode($key)), $key);
        }
    }

    public function testForgedQueueKeysAreRefreshedAsNothingAndNeverFail(): void
    {
        $this->install('queue', TriggerLevel::Statement);
        foreach (['nope', 'a|b|c', '', 'acme|notanint', 'acme|99999999999999999999', 'acme|01', '%|1', 'acme|1x'] as $forged) {
            $this->connection->execute("INSERT INTO fuzzphony_queue (index_name, doc_id) VALUES ('cs_lines', :k)", ['k' => $forged]);
        }

        $this->settle();

        self::assertSame(['acme|1', 'acme|2'], $this->ids('widget'), 'no document lost, none made up');
        self::assertSame(0, Coerce::int($this->connection->fetchValue("SELECT count(*) FROM fuzzphony_queue WHERE index_name = 'cs_lines'")));
    }

    #[DataProvider('modes')]
    public function testAPartitionedSourceKeyedByTwoColumnsIsFollowed(string $sync, TriggerLevel $level): void
    {
        $this->sync = $sync;
        $this->connection->execute('CREATE TABLE fz_cs_invoice (year integer NOT NULL, number integer NOT NULL, title text NOT NULL, PRIMARY KEY (year, number)) PARTITION BY LIST (year)');
        $this->connection->execute('CREATE TABLE fz_cs_invoice_2025 PARTITION OF fz_cs_invoice FOR VALUES IN (2025)');
        $this->connection->execute('CREATE TABLE fz_cs_invoice_2026 PARTITION OF fz_cs_invoice FOR VALUES IN (2026)');
        $this->connection->execute("INSERT INTO fz_cs_invoice VALUES (2025, 1, 'old invoice'), (2026, 1, 'new invoice')");
        $index = IndexDefinition::builder('cs_invoices')->fromTable('fz_cs_invoice', ['year', 'number'])->idType('int')
            ->field('title', 'A')->language('english')->sync($sync)->triggerLevel($level)->build();
        $this->fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$index]));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('cs_invoices');
        $settle = function () use ($index, $sync): void {
            if ($sync === 'queue') {
                new Worker($this->engine)->runOnce([$index]);
            }
        };
        $ids = fn(string $q): array => $this->fuzzphony->in('cs_invoices')->query($q)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();

        $this->connection->execute("UPDATE fz_cs_invoice SET year = 2026, number = 7, title = 'moved invoice' WHERE year = 2025");
        $settle();
        self::assertSame(['2026|7'], $ids('moved'), 'a row that moves to another partition');
        self::assertSame(2, $this->documents('cs_invoices'));

        $this->connection->execute('TRUNCATE fz_cs_invoice_2026');
        $settle();
        self::assertSame(0, $this->documents('cs_invoices'), 'truncating a partition is followed');
    }

    /**
     * docs/roles.md: the search role's table grants cover the sync of a write. A writer that holds only those (and its own rights on
     * its tables) writes a composite-keyed and a single-id index in every mode; the queue triggers' ON CONFLICT needs SELECT on the
     * queue's key columns, and nothing more of the queue is readable or deletable.
     */
    #[DataProvider('modes')]
    public function testAWriterWithTheSearchGrantsOnlyWritesInEveryMode(string $sync, TriggerLevel $level): void
    {
        if ($this->connection->fetchValue('SELECT rolsuper FROM pg_roles WHERE rolname = current_user') !== true) {
            self::markTestSkipped('needs a superuser connection');
        }
        $this->install($sync, $level, true);
        $role = PostgresTestCase::role('fz_cs_writer');
        $this->dropRole($role);
        $this->connection->execute(sprintf('CREATE ROLE %s', $role));
        $writer = PostgresTestCase::connect();
        try {
            foreach (new Grants(new Names(), false)->for(GrantRole::Search, array_map($this->fuzzphony->definition(...), ['cs_lines', 'cs_single'])) as $grant) {
                if ($grant->kind === Grant::TABLE) {
                    $this->connection->execute($grant->sql($role));
                }
            }
            $this->connection->execute(sprintf('GRANT SELECT, INSERT, UPDATE, DELETE, TRUNCATE ON fz_cs_line, fz_cs_tag, fz_cs_tenant TO %s', $role));
            $this->connection->execute(sprintf('GRANT USAGE ON SEQUENCE fz_cs_line_id_seq TO %s', $role));
            $writer->execute(sprintf('SET ROLE %s', $role));

            $writer->execute("INSERT INTO fz_cs_line (tenant, line_no, label) VALUES ('beta', 1, 'zebra lamp'), ('beta', 2, 'zebra chair')");
            $writer->execute("INSERT INTO fz_cs_line (tenant, line_no, label) VALUES ('beta', 3, 'zebra desk')");
            $writer->execute("UPDATE fz_cs_line SET line_no = 4 WHERE tenant = 'beta' AND line_no = 3"); // a key part changes
            $writer->execute("INSERT INTO fz_cs_tag VALUES ('acme', 1, 'quokka')");
            $writer->execute("INSERT INTO fz_cs_tenant VALUES ('acme', 'Wombat Ltd')");
            $writer->execute("UPDATE fz_cs_tenant SET title = 'Wombat Inc' WHERE code = 'acme'");
            $writer->execute("DELETE FROM fz_cs_line WHERE tenant = 'beta' AND line_no = 2");
            $this->settle();
            self::assertSame(['beta|1', 'beta|4'], $this->ids('zebra'));
            self::assertSame(['acme|1'], $this->ids('quokka'));
            self::assertSame(['acme|1', 'acme|2'], $this->ids('wombat'));
            self::assertCount(2, $this->ids('zebra', 'cs_single'));

            foreach (['SELECT queued_at FROM fuzzphony_queue', 'DELETE FROM fuzzphony_queue'] as $forbidden) {
                $refused = '';
                try {
                    $writer->execute($forbidden);
                } catch (\Throwable $e) {
                    $refused = $e->getMessage();
                }
                self::assertStringContainsString('permission denied', $refused, $forbidden . ' is refused to the writer');
            }

            // docs/roles.md: a TRUNCATE that empties a row-level queue index's own table wipes the index in the statement (the worker's
            // rights); the single-id index here is such an index, so that writer truncates the joined table instead
            $writer->execute($sync === 'queue' && $level === TriggerLevel::Row ? 'TRUNCATE fz_cs_tag' : 'TRUNCATE fz_cs_line');
            if ($sync === 'queue' && $level === TriggerLevel::Row) {
                $this->settle();
                self::assertSame([], $this->ids('quokka'), 'a TRUNCATE of a joined table by the writer is followed');
                $this->connection->execute('TRUNCATE fz_cs_line');
            }
            $this->settle();
            self::assertSame(0, $this->documents(), 'a TRUNCATE by the writer empties the index');
            self::assertSame(0, $this->documents('cs_single'));
        } finally {
            $writer->execute('RESET ROLE');
            $this->dropRole($role);
        }
    }

    public function testTheWatchColumnCountIgnoresAMissingTableAndAFailingCleanUp(): void
    {
        $definition = IndexDefinition::builder('cs_lines')
            ->fromQuery('SELECT tenant, line_no, label FROM fz_cs_line', ['tenant', 'line_no'])
            ->idType(['tenant' => 'string', 'line_no' => 'int'])->field('label', 'A')->language('english')
            ->watch('fz_cs_tag', 'SELECT l.tenant FROM fz_cs_line AS l WHERE l.tenant = :tenant AND l.line_no = :line_no', ['tenant', 'line_no'])->build();
        $this->fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$definition]));
        $this->fuzzphony->schema()->apply($this->connection);
        $problems = static fn(Fuzzphony $f): array => array_values(array_map(static fn(Check $c): string => $c->message, array_filter($f->inspect('cs_lines')->checks, static fn(Check $c): bool => $c->name === 'Watch on fz_cs_tag')));

        // the cleanup of the temporary view fails: the answer is the same
        $failing = new InterceptingConnection($this->connection, execute: static function (string $sql): void {
            if (str_starts_with($sql, 'DROP VIEW IF EXISTS')) {
                throw new \RuntimeException('the connection is gone');
            }
        });
        $other = new Fuzzphony(new PostgresEngine($failing), new IndexRegistry([$definition]));
        self::assertCount(1, $problems($other));

        // the watched table is gone: the trigger check says so, this one stays quiet
        $this->connection->execute('DROP TABLE fz_cs_tag CASCADE');
        self::assertSame([], $problems($this->fuzzphony));
    }

    public function testTheKeyRowChecksAreLeftOutWhenTheSourceCannotBeRead(): void
    {
        $definition = IndexDefinition::builder('cs_lines')
            ->fromQuery('SELECT tenant, line_no, label FROM fz_cs_line', ['tenant', 'line_no'])
            ->idType(['tenant' => 'string', 'line_no' => 'int'])->field('label', 'A')->language('english')->sync('manual')->build();
        $fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$definition]));
        $fuzzphony->schema()->apply($this->connection);
        $unreadable = new InterceptingConnection($this->connection, fetchAll: static function (string $sql): ?array {
            if (str_contains($sql, 'octet_length')) {
                throw new \RuntimeException('the source cannot be read');
            }

            return null;
        });

        $normal = $fuzzphony->inspect('cs_lines')->checks;
        $checks = new Fuzzphony(new PostgresEngine($unreadable), new IndexRegistry([$definition]))->inspect('cs_lines')->checks;

        self::assertLessThan(count($normal), count($checks), 'the key checks need rows; without them the others still run');
    }

    /** A watch query that is not placeholder-only is counted by the doctor: too few columns fail every write, too many are ignored. */
    public function testTheDoctorCountsTheColumnsOfACompositeWatchQuery(): void
    {
        $index = static fn(string $tagWatch): IndexDefinition => IndexDefinition::builder('cs_lines')
            ->fromQuery('SELECT tenant, line_no, label FROM fz_cs_line', ['tenant', 'line_no'])
            ->idType(['tenant' => 'string', 'line_no' => 'int'])->field('label', 'A')->language('english')
            ->watch('fz_cs_tag', $tagWatch, ['tenant', 'line_no'])->build();
        $doctor = function (IndexDefinition $definition): array {
            $this->fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([$definition]));
            $this->fuzzphony->schema()->apply($this->connection);

            return array_values(array_map(static fn(Check $c): string => $c->status->name . ' ' . $c->message, array_filter($this->fuzzphony->inspect('cs_lines')->problems(), static fn(Check $c): bool => $c->name === 'Watch on fz_cs_tag')));
        };

        self::assertSame(['Error the watch query returns 1 column(s) but a document id has 2 (tenant, line_no): every write of this table fails'], $doctor($index('SELECT l.tenant FROM fz_cs_line AS l WHERE l.tenant = :tenant AND l.line_no = :line_no')));
        self::assertSame(['Warning the watch query returns 3 column(s) but a document id has 2 (tenant, line_no): the extra columns are ignored'], $doctor($index('SELECT l.tenant, l.line_no, l.label FROM fz_cs_line AS l WHERE l.tenant = :tenant AND l.line_no = :line_no')));
        self::assertSame([], $doctor($index('SELECT l.tenant, l.line_no FROM fz_cs_line AS l WHERE l.tenant = :tenant AND l.line_no = :line_no')));
        self::assertSame([], $doctor($index('SELECT l.tenant, l.line_no FROM fz_cs_nowhere AS l WHERE l.tenant = :tenant AND l.line_no = :line_no')), 'a query that does not prepare is left to the other checks');
    }

    private function dropRole(string $role): void
    {
        if ($this->connection->fetchValue('SELECT 1 FROM pg_roles WHERE rolname = :r', ['r' => $role]) !== null) {
            $this->connection->execute(sprintf('DROP OWNED BY %s CASCADE', $role));
            $this->connection->execute(sprintf('DROP ROLE %s', $role));
        }
    }
}
