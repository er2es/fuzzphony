<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Command;

use Fuzzphony\Bundle\Command\SchemaCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

final class SchemaCommandTest extends TestCase
{
    private CommandTestCase $context;
    private CommandTester $tester;

    #[\Override]
    protected function setUp(): void
    {
        $this->context = new CommandTestCase();
        $this->tester = new CommandTester(new SchemaCommand($this->context->fuzzphony, $this->context->connection));
    }

    public function testDefaultRunPrintsSqlWithoutApplying(): void
    {
        $status = $this->tester->execute([], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('CREATE', $this->tester->getDisplay(true));
        self::assertStringContainsString('Nothing was executed', $this->tester->getDisplay(true));
        self::assertNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"), 'nothing should have been applied');
    }

    public function testApplyActuallyCreatesTheSchema(): void
    {
        $status = $this->tester->execute(['--apply' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('statement(s) applied', $this->tester->getDisplay(true));
        self::assertNotNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"), 'the sidecar table must now exist');
    }

    public function testDropRemovesTheSchemaAfterApplying(): void
    {
        $this->tester->execute(['--apply' => true], ['interactive' => false]);
        self::assertNotNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"));

        $status = $this->tester->execute(['--drop' => true, '--apply' => true, '--force' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"), 'the sidecar table must be gone');
        self::assertNotNull($this->context->connection->fetchValue("SELECT to_regclass('fz_product')"), 'the source table must never be touched');
    }

    public function testDropWithForceSkipsTheConfirmationEntirely(): void
    {
        $this->tester->execute(['--apply' => true], ['interactive' => false]);

        $status = $this->tester->execute(['--drop' => true, '--apply' => true, '--yes' => true], ['interactive' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringNotContainsString('Drop these Fuzzphony objects?', $this->tester->getDisplay(true));
        self::assertNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"));
    }

    public function testDropRefusesNonInteractivelyWithoutForce(): void
    {
        $this->tester->execute(['--apply' => true], ['interactive' => false]);
        self::assertNotNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"));

        $status = $this->tester->execute(['--drop' => true, '--apply' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Refusing to drop without confirmation: pass --force in non-interactive runs.', $this->tester->getDisplay(true));
        self::assertNotNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"), 'nothing should have been dropped');
    }

    public function testDropAsksAndProceedsOnYes(): void
    {
        $this->tester->execute(['--apply' => true], ['interactive' => false]);
        $this->tester->setInputs(['yes']);

        $status = $this->tester->execute(['--drop' => true, '--apply' => true]);

        self::assertSame(Command::SUCCESS, $status, $this->tester->getDisplay(true));
        self::assertStringContainsString('Drop these Fuzzphony objects? (yes/no) [no]:', $this->tester->getDisplay(true));
        self::assertNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"), 'the sidecar table must be gone');
    }

    public function testDropAsksAndRefusesOnNo(): void
    {
        $this->tester->execute(['--apply' => true], ['interactive' => false]);
        $this->tester->setInputs(['no']);

        $status = $this->tester->execute(['--drop' => true, '--apply' => true]);

        self::assertSame(Command::FAILURE, $status, $this->tester->getDisplay(true));
        self::assertStringContainsString('Drop these Fuzzphony objects? (yes/no) [no]:', $this->tester->getDisplay(true));
        self::assertNotNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"), 'nothing should have been dropped');
    }

    public function testDropAsksAndDefaultsToNoOnEmptyAnswer(): void
    {
        $this->tester->execute(['--apply' => true], ['interactive' => false]);
        $this->tester->setInputs(['']);

        $status = $this->tester->execute(['--drop' => true, '--apply' => true]);

        self::assertSame(Command::FAILURE, $status, $this->tester->getDisplay(true));
        self::assertNotNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"), 'nothing should have been dropped');
    }

    public function testDropExplainsWhatWillBeRemovedBeforeAsking(): void
    {
        $this->tester->execute(['--apply' => true], ['interactive' => false]);

        $this->tester->execute(['--drop' => true, '--apply' => true], ['interactive' => false]);

        self::assertStringContainsString(
            'This will drop the Fuzzphony objects for products: the sidecar table, its triggers, functions and queued rows; your source tables are not touched.',
            $this->tester->getDisplay(true),
        );
    }

    public function testDumpMigrationWritesAMigrationFile(): void
    {
        $directory = sys_get_temp_dir() . '/fuzzphony-schema-command-test-' . bin2hex(random_bytes(4));
        try {
            $status = $this->tester->execute(['--dump-migration' => $directory], ['interactive' => false]);

            self::assertSame(Command::SUCCESS, $status);
            $files = glob($directory . '/Version*.php');
            self::assertNotFalse($files);
            self::assertCount(1, $files);
            $contents = file_get_contents($files[0]);
            self::assertIsString($contents);
            self::assertStringContainsString('Fuzzphony search indexes', $contents);
            self::assertStringContainsString('isTransactional', $contents);
            // every plan records itself: the shared objects' row "*" (end of the global plan), then one row per index
            $upsert = '$this->addSql(\'INSERT INTO "public"."fuzzphony_meta" (index_name, layout_version,';
            self::assertSame(2, substr_count($contents, $upsert));
            self::assertStringContainsString("VALUES (\\'*\\', 2, ", $contents);
            // the last statement of up() records the index's layout and definition (var_export escapes the quotes)
            $last = substr($contents, (int) strrpos($contents, $upsert));
            self::assertStringStartsWith($upsert, $last);
            self::assertStringContainsString("VALUES (\\'products\\', 2, ", $last);
            self::assertStringContainsString('ON CONFLICT (index_name) DO UPDATE SET layout_version = EXCLUDED.layout_version', $last);
            // not transactional: the safety statements are session-level, and the session is given back at the end
            self::assertStringContainsString("SELECT pg_advisory_lock(hashtextextended(\\'fuzzphony:schema-apply\\', 0))", $contents);
            self::assertStringNotContainsString('pg_advisory_xact_lock', $contents);
            self::assertStringNotContainsString('SET LOCAL', $contents);
            self::assertStringContainsString("SET lock_timeout = ", $contents);
            self::assertStringContainsString(", false)", $contents);
            self::assertStringContainsString("SELECT pg_advisory_unlock(hashtextextended(\\'fuzzphony:schema-apply\\', 0))", $contents);
            self::assertStringContainsString("addSql('RESET lock_timeout')", $contents);
            self::assertNull($this->context->connection->fetchValue("SELECT to_regclass('fuzzphony_products')"), 'dumping a migration must not apply anything');
        } finally {
            $leftover = glob($directory . '/*.php');
            array_map('unlink', $leftover !== false ? $leftover : []);
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testDumpMigrationFailsCleanlyWhenTheDirectoryCannotBeCreated(): void
    {
        // A plain file already occupies that path, so mkdir() cannot turn it into a directory.
        // mkdir() raises a PHP warning on failure, which a temporary error handler swallows.
        $path = sys_get_temp_dir() . '/fuzzphony-schema-command-test-blocked-' . bin2hex(random_bytes(4));
        file_put_contents($path, 'not a directory');
        set_error_handler(static fn(int $errno, string $errstr): bool => str_contains($errstr, 'mkdir()'));
        try {
            $status = $this->tester->execute(['--dump-migration' => $path], ['interactive' => false]);
        } finally {
            restore_error_handler();
            unlink($path);
        }

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Cannot create directory', $this->tester->getDisplay(true));
    }

    public function testARoleThatCannotCreateTriggersOnTheWatchedTableGetsAnActionableMessageAndNothingIsApplied(): void
    {
        $connection = $this->context->connection;
        if ($connection->fetchValue('SELECT rolsuper OR rolcreaterole FROM pg_roles WHERE rolname = current_user') !== true) {
            self::markTestSkipped('The connection user cannot create roles.');
        }
        $tester = new CommandTester(new SchemaCommand(
            new Fuzzphony(new PostgresEngine($connection, schema: 'fuzzphony_nt'), new IndexRegistry([Indexes::products('queue')])),
            $connection,
        ));
        $role = 'fz_no_trigger_' . getmypid();
        $connection->execute('DROP SCHEMA IF EXISTS fuzzphony_nt CASCADE');
        $connection->execute(sprintf('DROP ROLE IF EXISTS %s', $role));
        $connection->execute(sprintf('CREATE ROLE %s', $role));
        try {
            // The role owns Fuzzphony's own schema (like an application role in a dedicated schema) but only reads the application's tables.
            $connection->execute(sprintf('CREATE SCHEMA fuzzphony_nt AUTHORIZATION %s', $role));
            $connection->execute(sprintf('GRANT CREATE ON DATABASE %s TO %s', Coerce::str($connection->fetchValue('SELECT current_database()')), $role));
            $connection->execute(sprintf('GRANT USAGE ON SCHEMA public TO %s', $role));
            $connection->execute(sprintf('GRANT SELECT ON fz_product, fz_brand TO %s', $role));
            $connection->execute(sprintf('SET ROLE %s', $role));
            try {
                $status = $tester->execute(['--apply' => true], ['interactive' => false]);
            } finally {
                $connection->execute('RESET ROLE');
            }
        } finally {
            $connection->execute('DROP SCHEMA IF EXISTS fuzzphony_nt CASCADE');
            $connection->execute(sprintf('DROP OWNED BY %s', $role));
            $connection->execute(sprintf('DROP ROLE %s', $role));
        }

        $display = preg_replace('/\s+/', ' ', $tester->getDisplay(true));
        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('cannot create the triggers on the table fz_product', (string) $display);
        self::assertStringContainsString('owner of the table (or hold its TRIGGER privilege)', (string) $display);
        self::assertStringContainsString('sync: manual', (string) $display);
        self::assertStringNotContainsString('statement(s) applied', (string) $display);
        self::assertNull($connection->fetchValue("SELECT to_regclass('fuzzphony_nt.fuzzphony_products')"), 'the apply is transactional: nothing was created');
    }

    /** @param list<array<string, mixed>>|null $rows */
    private function failing(string $needle, ?array $rows = null): Connection
    {
        return new class ($this->context->connection, $needle, $rows) implements Connection {
            /** @param list<array<string, mixed>>|null $rows */
            public function __construct(private readonly Connection $inner, private readonly string $needle, private readonly ?array $rows) {}

            #[\Override]
            public function fetchAll(string $sql, array $params = []): array
            {
                return $this->rows !== null && str_contains($sql, 'FROM pg_index AS i') ? $this->rows : $this->inner->fetchAll($sql, $params);
            }

            #[\Override]
            public function fetchValue(string $sql, array $params = []): mixed
            {
                return $this->inner->fetchValue($sql, $params);
            }

            #[\Override]
            public function execute(string $sql, array $params = []): int
            {
                if (str_contains($sql, $this->needle)) {
                    throw new \PDOException('simulated failure');
                }

                return $this->inner->execute($sql, $params);
            }

            #[\Override]
            public function transactional(callable $callback): mixed
            {
                return $this->inner->transactional(fn(): mixed => $callback($this));
            }

            #[\Override]
            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }
        };
    }

    public function testAFailedCleanupDropIsAWarningAndTheApplyStillSucceeds(): void
    {
        $tester = new CommandTester(new SchemaCommand($this->context->fuzzphony, $this->failing('DROP INDEX CONCURRENTLY', [['name' => 'public.old_idx']])));

        $status = $tester->execute(['--apply' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('public.old_idx', $tester->getDisplay(true));
        self::assertStringContainsString('simulated failure', preg_replace('/\s+/', ' ', $tester->getDisplay(true)) ?? '');
    }

    public function testATriggerFailureThatIsNoPermissionProblemPassesAsItIs(): void
    {
        $tester = new CommandTester(new SchemaCommand(
            new Fuzzphony($this->context->engine, new IndexRegistry([Indexes::products('queue')])),
            $this->failing('TRIGGER'),
        ));

        $this->expectException(EngineFailure::class);
        $tester->execute(['--apply' => true], ['interactive' => false]);
    }

    public function testCompletesIndexNames(): void
    {
        $completion = new CommandCompletionTester(new SchemaCommand($this->context->fuzzphony, $this->context->connection));

        self::assertSame(['products'], $completion->complete(['']));
    }
}
