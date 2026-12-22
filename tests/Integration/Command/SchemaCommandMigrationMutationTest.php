<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Command;

use Fuzzphony\Bundle\Command\SchemaCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Schema\SchemaPlan;
use Fuzzphony\Core\Schema\Statement;
use Fuzzphony\Core\Support\Coerce;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** fuzzphony:schema: the exact text of a dumped migration, the permission message and the restart hints. */
final class SchemaCommandMigrationMutationTest extends TestCase
{
    private CommandTestCase $context;

    #[\Override]
    protected function setUp(): void
    {
        $this->context = new CommandTestCase();
    }

    private function linkagePlan(): SchemaPlan
    {
        return new SchemaPlan([
            new Statement('SELECT 1 /* plain */', 'A plain statement of linkage'),
            new Statement("SELECT set_config('search_path', 'x', false)", 'Starts like the pin but is not one'),
            new Statement('SELECT foo(1, true)', 'Ends like the pin but is not one'),
            new Statement('SELECT {name} /* each */', 'A statement for each name', forEach: 'SELECT 1 AS name'),
            new Statement('SELECT :pepper /* secret */', 'A statement with a secret', params: ['pepper' => 'x']),
        ]);
    }

    public function testTheDumpedMigrationHasExactlyTheStatementsOfThePlanAtSessionLevelAndGivesTheSessionBack(): void
    {
        $linkage = $this->linkagePlan();
        $engine = $this->context->fuzzphony->engine();
        $indexes = $this->context->fuzzphony->registry()->all();
        $plan = $engine->globalSchema(...$indexes)->merge($linkage);
        foreach ($indexes as $index) {
            $plan = $plan->merge($engine->indexSchema($index));
        }
        $expected = [];
        foreach ($plan->statements as $statement) {
            if ($statement->forEach !== null || $statement->params !== []) {
                continue;
            }
            $sql = $statement->sql;
            if (str_starts_with($sql, 'SELECT pg_advisory_xact_lock(')) {
                $sql = 'SELECT pg_advisory_lock(' . substr($sql, strlen('SELECT pg_advisory_xact_lock('));
            } elseif (str_starts_with($sql, 'SET LOCAL lock_timeout')) {
                $sql = 'SET lock_timeout' . substr($sql, strlen('SET LOCAL lock_timeout'));
            } elseif (str_starts_with($sql, "SELECT set_config('search_path',") && str_ends_with($sql, ', true)')) {
                $sql = substr($sql, 0, -strlen(', true)')) . ', false)';
            }
            $expected[] = sprintf("        // %s\n        \$this->addSql(%s);", $statement->description, var_export($sql, true));
        }
        self::assertGreaterThan(30, count($expected));
        self::assertLessThan(count($plan->statements), count($expected), 'the plan holds statements the dump must leave out');
        $body = implode("\n", $expected)
            . "\n        // Give the session back: the apply lock, the lock timeout and the pinned search path\n"
            . "        \$this->addSql('RESET lock_timeout');\n"
            . "        \$this->addSql('RESET search_path');\n"
            . "        \$this->addSql('SELECT pg_advisory_unlock(hashtextextended(\\'fuzzphony:schema-apply\\', 0))');";

        $directory = sys_get_temp_dir() . '/fuzzphony-schema-migration-' . bin2hex(random_bytes(4));
        try {
            $tester = new CommandTester(new SchemaCommand($this->context->fuzzphony, $this->context->connection, linkage: $linkage));
            $status = $tester->execute(['--dump-migration' => $directory, '--namespace' => 'App\\Migrations'], ['interactive' => false]);
            self::assertSame(Command::SUCCESS, $status);
            $files = glob($directory . '/Version*.php');
            self::assertIsArray($files);
            self::assertCount(1, $files);
            $contents = (string) file_get_contents($files[0]);
        } finally {
            $leftover = glob($directory . '/*.php');
            array_map('unlink', $leftover !== false ? $leftover : []);
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        self::assertStringContainsString("    public function up(Schema \$schema): void\n    {\n" . $body . "\n    }\n", $contents);
        self::assertStringContainsString("namespace App\\Migrations;\n", $contents);
        self::assertStringContainsString("A plain statement of linkage\n        \$this->addSql('SELECT 1 /* plain */');", $contents);
        self::assertStringNotContainsString('A statement for each name', $contents);
        self::assertStringNotContainsString('A statement with a secret', $contents);
    }

    /** @param list<string> $failing statements containing one of these fail with a permission error on "zz_table" */
    private function denying(array $failing): Connection
    {
        return new class ($this->context->connection, $failing) implements Connection {
            /** @param list<string> $failing */
            public function __construct(private readonly Connection $inner, private readonly array $failing) {}

            #[\Override]
            public function fetchAll(string $sql, array $params = []): array
            {
                return $this->inner->fetchAll($sql, $params);
            }

            #[\Override]
            public function fetchValue(string $sql, array $params = []): mixed
            {
                return $this->inner->fetchValue($sql, $params);
            }

            #[\Override]
            public function execute(string $sql, array $params = []): int
            {
                foreach ($this->failing as $needle) {
                    if (str_contains($sql, $needle)) {
                        throw new \PDOException('SQLSTATE[42501]: Insufficient privilege: permission denied for table zz_table');
                    }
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

    private function applyWithFailureIn(string $statementSql): CommandTester
    {
        $tester = new CommandTester(new SchemaCommand(
            $this->context->fuzzphony,
            $this->denying(['zz_probe']),
            linkage: new SchemaPlan([new Statement($statementSql, 'A probe')]),
        ));
        $tester->execute(['--apply' => true], ['interactive' => false]);

        return $tester;
    }

    public function testAPermissionFailureOfATriggerStatementNamesTheTableWhateverTheStatementIs(): void
    {
        foreach (["SELECT 'zz_probe TRIGGER'", "SELECT 'zz_probe watch_install'", "SELECT 'zz_probe trigger watch_install'"] as $sql) {
            $tester = $this->applyWithFailureIn($sql);
            $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay(true));

            self::assertSame(Command::FAILURE, $tester->getStatusCode(), $sql);
            self::assertStringContainsString(
                '[ERROR] This database role cannot create the triggers on the table zz_table: it needs to be the owner of the table (or hold its TRIGGER privilege) for sync: queue or trigger. '
                . 'Nothing was applied (the apply is one transaction). '
                . 'Either run fuzzphony:schema --apply as the table owner (or grant the privilege), or use sync: manual, which needs no triggers: call refresh() after a change, or fuzzphony:reindex '
                . '(see docs/sync.md, "A database where you cannot create triggers").',
                $display,
                $sql,
            );
        }
    }

    public function testThePermissionMessageIsSeparatedFromTheProgressBarByABlankLine(): void
    {
        $display = $this->applyWithFailureIn("SELECT 'zz_probe TRIGGER'")->getDisplay(true);

        self::assertMatchesRegularExpression('/\d+\/\d+ \[[^\]]+\]\s+\d+%\n\n \[ERROR\]/', $display);
    }

    public function testAPermissionFailureOfAnOtherStatementIsNotRewritten(): void
    {
        $this->expectException(EngineFailure::class);
        $this->applyWithFailureIn("SELECT 'zz_probe plain'");
    }

    public function testADroppedLongLivedIndexAsksForARestartOfLongRunningProcesses(): void
    {
        $oid = Coerce::str($this->context->connection->fetchValue("SELECT 'fz_product'::regclass::oid::text"));
        $connection = new class ($this->context->connection, $oid . '.zz_open') implements Connection {
            private int $calls = 0;

            public function __construct(private readonly Connection $inner, private readonly string $column) {}

            #[\Override]
            public function fetchAll(string $sql, array $params = []): array
            {
                if (str_contains($sql, 'FROM pg_index AS i')) {
                    return ++$this->calls === 1 ? [['col' => $this->column]] : [];
                }

                return $this->inner->fetchAll($sql, $params);
            }

            #[\Override]
            public function fetchValue(string $sql, array $params = []): mixed
            {
                return $this->inner->fetchValue($sql, $params);
            }

            #[\Override]
            public function execute(string $sql, array $params = []): int
            {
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
        $tester = new CommandTester(new SchemaCommand($this->context->fuzzphony, $connection));

        $status = $tester->execute(['--apply' => true], ['interactive' => false]);

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay(true));
        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString(
            '[WARNING] An index was dropped that the engine looks up once per process (an open-class index that is no longer needed): restart long-running processes (Messenger workers, RoadRunner, FrankenPHP) so that their searches stop reading the expression it served (the same results, but without the index), or call PostgresEngine::resetCaches().',
            $display,
        );
        self::assertStringNotContainsString('An index was added', $display);
    }

    public function testEveryRoleOfTheGrantsEndsWithABlankLine(): void
    {
        $tester = new CommandTester(new SchemaCommand($this->context->fuzzphony, $this->context->connection));

        $tester->execute(['--dump-grants' => true], ['interactive' => false]);

        $display = $tester->getDisplay(true);
        self::assertStringContainsString("run this after every fuzzphony:schema --apply.\n\n-- worker: ", $display);
        self::assertStringContainsString("run this after every fuzzphony:schema --apply.\n\n-- admin: ", $display);
        self::assertStringEndsWith("may create them from PostgreSQL 13).\n\n", $display);
    }
}
