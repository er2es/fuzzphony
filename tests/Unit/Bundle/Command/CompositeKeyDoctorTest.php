<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Bundle\Command\CompositeKeyChecks;
use Fuzzphony\Bundle\Command\DoctorCommand;
use Fuzzphony\Bundle\Command\ReindexCommand;
use Fuzzphony\Bundle\Command\SchemaCommand;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Registry\IndexRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** The doctor's definition-level checks of composite keys, and the shared "no indexes" behaviour of schema, reindex and doctor. */
final class CompositeKeyDoctorTest extends TestCase
{
    private static function lines(string $name, string $sync = 'queue', string $table = 'order_line'): IndexDefinition
    {
        return IndexDefinition::builder($name)->fromTable($table, ['order_id', 'line_no'])->sync($sync)->field('note', 'A')->build();
    }

    public function testASingleIdIndexHasNoCompositeChecks(): void
    {
        $single = IndexDefinition::builder('p')->fromTable('p')->field('name', 'A')->build();

        self::assertSame([], CompositeKeyChecks::of($single, [$single]));
    }

    public function testACompositeIndexNamesItsKeyAndItsOwnTriggers(): void
    {
        $a = self::lines('a');
        $checks = CompositeKeyChecks::of($a, [$a]);

        self::assertSame('id (order_id, line_no)', $checks[0]->message);
        self::assertSame('Composite triggers', $checks[1]->name);
        self::assertCount(2, $checks);
        self::assertSame(CheckStatus::Ok, $checks[1]->status);
    }

    public function testSeveralCompositeIndexesOnOneTableWarnAboutTheWriteCost(): void
    {
        $a = self::lines('a');
        $b = self::lines('b');
        $checks = CompositeKeyChecks::of($a, [$a, $b]);

        self::assertSame(CheckStatus::Warning, $checks[2]->status);
        self::assertStringContainsString('also watched by the composite index(es) b', $checks[2]->message);
        self::assertStringContainsString('docs/sync.md', (string) $checks[2]->fix);
    }

    public function testAGrantedKeyPartIsAWarningWithoutAnyValue(): void
    {
        $a = IndexDefinition::builder('a')->fromTable('order_line', ['order_id', 'line_no'])->field('line_no', 'A', granted: 'ROLE_X')->build();
        $checks = CompositeKeyChecks::of($a, [$a]);

        self::assertSame(CheckStatus::Warning, $checks[1]->status);
        self::assertStringContainsString('field line_no is guarded by "granted" but is part of the id', $checks[1]->message);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyRegistryCommands(): iterable
    {
        yield 'doctor' => ['doctor'];
        yield 'schema' => ['schema'];
        yield 'reindex' => ['reindex'];
    }

    #[DataProvider('emptyRegistryCommands')]
    public function testWithoutIndexesTheCommandSaysSoAndExitsWithZero(string $which): void
    {
        $fuzzphony = new Fuzzphony(self::createStub(Engine::class), new IndexRegistry());
        $command = match ($which) {
            'doctor' => new DoctorCommand($fuzzphony),
            'schema' => new SchemaCommand($fuzzphony, self::createStub(Connection::class)),
            default => new ReindexCommand($fuzzphony),
        };
        $tester = new CommandTester($command);

        $status = $tester->execute([], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('No search index is configured: nothing to do.', $tester->getDisplay(true));
    }
}
