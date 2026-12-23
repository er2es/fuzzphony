<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\DoctorCommand;
use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\InspectionReport;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** What fuzzphony:doctor prints and exits with for each kind of check, against an engine that reports canned checks. */
final class DoctorCommandReportTest extends TestCase
{
    public function testTheTextReportListsEveryCheckWithItsSymbolAndTheFixesOfTheProblems(): void
    {
        $tester = $this->tester([
            Check::ok('Table', 'fuzzphony_products exists'),
            Check::warning('Coverage', '3 documents missing', 'bin/console fuzzphony:reindex products'),
            Check::error('Trigger', 'trigger missing', 'CREATE TRIGGER x'),
            Check::skipped('Queue', 'manual sync'),
            Check::warning('Statistics', 'stale'),
        ]);

        $status = $tester->execute([], ['interactive' => false]);

        $display = $tester->getDisplay(true);
        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString("Index \"products\"\n", $display);
        self::assertMatchesRegularExpression('/^ {6}Check {8}Result +$/m', $display, 'the first, symbol column has no title');
        self::assertMatchesRegularExpression('/^\s+✔\s+Table\s+fuzzphony_products exists\s*$/m', $display);
        self::assertMatchesRegularExpression('/^\s+!\s+Coverage\s+3 documents missing\s*$/m', $display);
        self::assertMatchesRegularExpression('/^\s+✘\s+Trigger\s+trigger missing\s*$/m', $display);
        self::assertMatchesRegularExpression('/^\s+-\s+Queue\s+manual sync\s*$/m', $display);
        self::assertStringContainsString(' Fix for "Coverage": bin/console fuzzphony:reindex products', $display);
        self::assertStringContainsString(' Fix for "Trigger": CREATE TRIGGER x', $display);
        self::assertSame(2, substr_count($display, 'Fix for'), 'a problem without a fix, and the checks that are fine, have none');
        self::assertStringContainsString('Problems found; see the fixes above.', $display);
    }

    public function testTheSectionShowsWhereTheDefinitionCameFrom(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('inspect')->willReturnCallback(static fn(IndexDefinition $index): InspectionReport => new InspectionReport($index->name, [Check::ok('Table', 'fine')]));
        $registry = new IndexRegistry([Indexes::products('manual')]);
        $registry->annotateOrigin('products', 'definition class App\ProductAdminIndex');
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony($engine, $registry)));

        $tester->execute([], ['interactive' => false]);

        self::assertStringContainsString('Index "products" (definition class App\ProductAdminIndex)', $tester->getDisplay(true));
    }

    public function testACompositeKeyIndexGetsItsDefinitionLevelChecks(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('inspect')->willReturnCallback(static fn(IndexDefinition $index): InspectionReport => new InspectionReport($index->name, [Check::ok('Table', 'fine')]));
        $lines = IndexDefinition::builder('lines')->fromTable('order_line', ['order_id', 'line_no'])->sync('queue')->field('note', 'A')->build();
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony($engine, new IndexRegistry([$lines]))));

        $tester->execute([], ['interactive' => false]);

        self::assertMatchesRegularExpression('/Composite key\s+id \(order_id, line_no\)/', $tester->getDisplay(true));
    }

    /** No check can be made there: one readable line instead of an SQL error. */
    public function testAServerThatIsTooOldIsNamed(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('fetchValue')->willReturn('140012');
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony(new PostgresEngine($connection), new IndexRegistry([Indexes::products('manual')]))));

        self::assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
        self::assertSame('[ERROR] Fuzzphony needs PostgreSQL 15 or later, and this is PostgreSQL 14.', trim($tester->getDisplay(true)));
    }

    /** Only missing rights are a line of the report. */
    public function testAnyOtherFailureOfACheckIsNotHidden(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('inspect')->willThrowException(new \RuntimeException('the connection was lost'));
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony($engine, new IndexRegistry([Indexes::products('manual')]))));

        $this->expectExceptionMessage('the connection was lost');
        $tester->execute([], ['interactive' => false]);
    }

    /** @return iterable<string, array{list<Check>, bool, string, int}> */
    public static function outcomes(): iterable
    {
        $ok = [Check::ok('A', 'fine'), Check::skipped('B', 'n/a')];
        $warn = [Check::ok('A', 'fine'), Check::warning('B', 'hmm')];
        $error = [Check::warning('A', 'hmm'), Check::error('B', 'broken')];

        yield 'healthy' => [$ok, false, 'All checks passed.', Command::SUCCESS];
        yield 'healthy, strict' => [$ok, true, 'All checks passed.', Command::SUCCESS];
        yield 'warnings' => [$warn, false, 'Healthy, with warnings.', Command::SUCCESS];
        yield 'warnings, strict' => [$warn, true, 'Healthy, with warnings.', Command::FAILURE];
        yield 'errors' => [$error, false, 'Problems found; see the fixes above.', Command::FAILURE];
        yield 'errors, strict' => [$error, true, 'Problems found; see the fixes above.', Command::FAILURE];
    }

    /** @param list<Check> $checks */
    #[DataProvider('outcomes')]
    public function testTheTextReportEndsWithTheWorstStatusAndTheExitCode(array $checks, bool $strict, string $message, int $exit): void
    {
        $tester = $this->tester($checks);

        $status = $tester->execute(['--strict' => $strict], ['interactive' => false]);

        self::assertSame($exit, $status, $tester->getDisplay(true));
        self::assertStringContainsString($message, $tester->getDisplay(true));
    }

    /** @param list<Check> $checks */
    #[DataProvider('outcomes')]
    public function testFailOnWarningIsTheLongFormOfStrict(array $checks, bool $strict, string $message, int $exit): void
    {
        $tester = $this->tester($checks);

        $status = $tester->execute($strict ? ['--fail-on' => 'warning'] : ['--fail-on' => 'error'], ['interactive' => false]);

        self::assertSame($exit, $status, $tester->getDisplay(true));
    }

    public function testFailOnWarningAlsoGovernsThePrometheusSnapshot(): void
    {
        self::assertSame(Command::FAILURE, $this->tester([Check::warning('A', 'x')])->execute(['--format' => 'prometheus', '--fail-on' => 'warning']));
        self::assertSame(Command::SUCCESS, $this->tester([Check::warning('A', 'x')])->execute(['--format' => 'prometheus']));
    }

    public function testFailOnTakesErrorOrWarningOnly(): void
    {
        $tester = $this->tester([Check::ok('A', 'x')]);

        self::assertSame(Command::INVALID, $tester->execute(['--fail-on' => 'notice']));
        self::assertStringContainsString('--fail-on must be "error" or "warning"', $tester->getDisplay(true));
    }

    /** @param list<Check> $checks */
    #[DataProvider('outcomes')]
    public function testThePrometheusSnapshotExitsLikeTheTextReport(array $checks, bool $strict, string $message, int $exit): void
    {
        $tester = $this->tester($checks);

        $status = $tester->execute(['--format' => 'prometheus', '--strict' => $strict], ['interactive' => false]);

        self::assertSame($exit, $status, $tester->getDisplay(true));
        self::assertStringNotContainsString($message, $tester->getDisplay(true), 'no prose in the snapshot');
    }

    public function testPrometheusLabelValuesAreEscapedAndNotTreatedAsConsoleMarkup(): void
    {
        $tester = $this->tester([Check::ok('Linkage "a\\b" <info>x</info>' . "\n" . 'second', 'x')]);

        $tester->execute(['--format' => 'prometheus'], ['interactive' => false]);

        self::assertStringContainsString(
            'fuzzphony_doctor_check{index="products",check="Linkage \\"a\\\\b\\" <info>x</info>\\nsecond"} 1',
            $tester->getDisplay(),
        );
    }

    public function testThePrometheusSnapshotIsOneIfTheCheckIsOkAndZeroOtherwise(): void
    {
        $tester = $this->tester([Check::ok('Table', 'x'), Check::warning('Coverage', 'x'), Check::error('Trigger', 'x'), Check::skipped('Queue', 'x')]);

        $tester->execute(['--format' => 'prometheus'], ['interactive' => false]);

        self::assertSame(
            [
                '# HELP fuzzphony_doctor_check Doctor check result per index: 1 = ok, 0 = not ok.',
                '# TYPE fuzzphony_doctor_check gauge',
                'fuzzphony_doctor_check{index="products",check="Table"} 1',
                'fuzzphony_doctor_check{index="products",check="Coverage"} 0',
                'fuzzphony_doctor_check{index="products",check="Trigger"} 0',
                'fuzzphony_doctor_check{index="products",check="Queue"} 0',
            ],
            array_values(array_filter(array_map('trim', explode("\n", $tester->getDisplay(true))), static fn(string $line): bool => $line !== '')),
        );
    }

    public function testEachPrometheusMetricHasOneHelpAndTypeAndItsSamplesAreGrouped(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('inspect')->willReturnCallback(static fn(IndexDefinition $index): InspectionReport => new InspectionReport($index->name, [Check::ok('Table', 'x')]));
        $engine->method('queueSize')->willReturn(3);
        $second = IndexDefinition::builder('other')->fromQuery('SELECT id, name FROM t')->watch('t')->field('name', 'A')->sync('queue')->build();
        $tester = new CommandTester(new DoctorCommand(new Fuzzphony($engine, new IndexRegistry([Indexes::products('queue'), $second]))));

        $tester->execute(['--format' => 'prometheus'], ['interactive' => false]);

        $lines = array_values(array_filter(array_map('trim', explode("\n", $tester->getDisplay(true))), static fn(string $line): bool => $line !== ''));
        self::assertSame(
            [
                '# HELP fuzzphony_doctor_check Doctor check result per index: 1 = ok, 0 = not ok.',
                '# TYPE fuzzphony_doctor_check gauge',
                'fuzzphony_doctor_check{index="products",check="Table"} 1',
                'fuzzphony_doctor_check{index="other",check="Table"} 1',
                '# HELP fuzzphony_queue_depth Pending jobs in the sync queue per queue-mode index.',
                '# TYPE fuzzphony_queue_depth gauge',
                'fuzzphony_queue_depth{index="products"} 3',
                'fuzzphony_queue_depth{index="other"} 3',
            ],
            $lines,
        );
    }

    /** @param list<Check> $checks */
    private function tester(array $checks): CommandTester
    {
        $engine = self::createStub(Engine::class);
        $engine->method('inspect')->willReturnCallback(static fn(IndexDefinition $index): InspectionReport => new InspectionReport($index->name, $checks));

        return new CommandTester(new DoctorCommand(new Fuzzphony($engine, new IndexRegistry([Indexes::products('manual')]))));
    }
}
