<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\WorkerCommand;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Sync\MaintenanceJob;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

/** fuzzphony:worker: the start-up decisions, the memory limit, the signals. */
final class WorkerCommandBehaviourMutationTest extends TestCase
{
    /** @param list<MaintenanceJob> $jobs */
    private function command(array $jobs = [], bool $withQueueIndex = true, ?\Closure $onQueue = null): WorkerCommand
    {
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturnCallback(static function () use ($onQueue): int {
            if ($onQueue !== null) {
                $onQueue();
            }

            return 0;
        });
        $manual = IndexDefinition::builder('shirts')->fromQuery('SELECT id, name FROM fz_shirt')->sync('manual')->field('name', 'A')->build();

        return new WorkerCommand(
            new Fuzzphony($engine, new IndexRegistry($withQueueIndex ? [Indexes::products('queue')] : [$manual])),
            idleSleep: 0.0,
            jobs: $jobs,
        );
    }

    private function job(): MaintenanceJob
    {
        return new class implements MaintenanceJob {
            #[\Override]
            public function run(): ?string
            {
                return null;
            }
        };
    }

    public function testWithoutQueueIndexesAndJobsThereIsNothingToDoAndNothingRuns(): void
    {
        $tester = new CommandTester($this->command(withQueueIndex: false));

        $status = $tester->execute(['--once' => true, '--time-limit' => '1'], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('No index uses the "queue" sync mode; nothing to do.', $tester->getDisplay(true));
        self::assertStringNotContainsString('Processed', $tester->getDisplay(true));
    }

    public function testQueueIndexesAreWorkedOffWithoutAnyJob(): void
    {
        $tester = new CommandTester($this->command());

        $tester->execute(['--once' => true, '--time-limit' => '1'], ['interactive' => false]);

        self::assertStringNotContainsString('nothing to do', $tester->getDisplay(true));
        self::assertStringContainsString('Processed 0 queued item(s).', $tester->getDisplay(true));
    }

    public function testJobsRunEvenWithoutQueueIndexes(): void
    {
        $tester = new CommandTester($this->command([$this->job()], withQueueIndex: false));

        $tester->execute(['--once' => true, '--time-limit' => '1'], ['interactive' => false]);

        self::assertStringNotContainsString('nothing to do', $tester->getDisplay(true));
        self::assertStringContainsString('Processed 0 queued item(s).', $tester->getDisplay(true));
    }

    public function testOnceDrainsOnceAndDoesNotStartTheLoop(): void
    {
        $tester = new CommandTester($this->command());

        $status = $tester->execute(['--once' => true, '--time-limit' => '1'], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame("Processed 0 queued item(s).\n", $tester->getDisplay(true));
    }

    public function testWithoutOnceTheWorkerLoopsUntilTheMemoryLimitIsExceeded(): void
    {
        $cycles = 0;
        $tester = new CommandTester($this->command(onQueue: static function () use (&$cycles): void {
            ++$cycles;
        }));

        // the time limit is only a safety net: a worker that ignores the memory limit would run until it
        $status = $tester->execute(['--memory-limit' => '1', '--time-limit' => '1'], ['interactive' => false]);

        $display = $tester->getDisplay(true);
        self::assertSame(1, $cycles, 'one cycle, then the memory limit stops the worker');
        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Worker started for: products (Ctrl+C / SIGTERM stops gracefully)', $display);
        self::assertMatchesRegularExpression('/Memory use \d+ bytes exceeded --memory-limit; stopping\.\nStopped after 0 item\(s\)\.\n/', $display);
        self::assertStringNotContainsString('Processed', $display);
    }

    public function testAWorkerWithJobsOnlySaysSo(): void
    {
        $tester = new CommandTester($this->command([$this->job()], withQueueIndex: false));

        $tester->execute(['--memory-limit' => '1'], ['interactive' => false]);

        self::assertStringContainsString('Worker started for: maintenance jobs only (', $tester->getDisplay(true));
    }

    public function testAGenerousMemoryLimitDoesNotStopTheWorkerButASignalDoes(): void
    {
        $calls = 0;
        $command = null;
        $command = $this->command(onQueue: static function () use (&$calls, &$command): void {
            ++$calls;
            if ($calls === 3) {
                self::assertInstanceOf(WorkerCommand::class, $command);
                self::assertFalse($command->handleSignal(15), 'the current batch is finished first');
            }
        });
        $tester = new CommandTester($command);

        $status = $tester->execute(['--memory-limit' => '4G', '--time-limit' => '1'], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(3, $calls);
        self::assertStringNotContainsString('exceeded', $tester->getDisplay(true));
        self::assertStringContainsString('Stopped after 0 item(s).', $tester->getDisplay(true));
    }

    public function testASignalWithoutARunningWorkerIsHarmless(): void
    {
        self::assertFalse($this->command()->handleSignal(15));
    }

    public function testTheSubscribedSignalsAreTermIntAndQuit(): void
    {
        if (!defined('SIGTERM')) {
            self::markTestSkipped('pcntl is not loaded: the command subscribes to no signal.');
        }

        self::assertSame([\SIGTERM, \SIGINT, \SIGQUIT], $this->command()->getSubscribedSignals());
    }

    public function testAMalformedMemoryLimitIsRefusedWithTheValueInTheMessage(): void
    {
        $tester = new CommandTester($this->command());

        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('--memory-limit takes bytes or a number with K, M or G (128M), "128Mfoo" given.');
        $tester->execute(['--memory-limit' => '128Mfoo', '--time-limit' => '1'], ['interactive' => false]);
    }

    /** @return iterable<string, array{0: string, 1: int}> */
    public static function limits(): iterable
    {
        yield 'plain bytes' => ['512', 512];
        yield 'kilobytes' => ['3K', 3072];
        yield 'megabytes' => ['2M', 2 * 1024 * 1024];
        yield 'gigabytes' => ['2G', 2 * 1024 * 1024 * 1024];
        yield 'lowercase' => ['3k', 3072];
        yield 'lowercase mega' => ['5m', 5 * 1024 * 1024];
        yield 'lowercase giga' => ['1g', 1024 * 1024 * 1024];
        yield 'zero' => ['0', 0];
    }

    #[DataProvider('limits')]
    public function testTheMemoryLimitIsConvertedToBytes(string $limit, int $bytes): void
    {
        self::assertSame($bytes, new \ReflectionMethod(WorkerCommand::class, 'bytes')->invoke(null, $limit));
    }

    public function testNoMemoryLimitIsNull(): void
    {
        self::assertNull(new \ReflectionMethod(WorkerCommand::class, 'bytes')->invoke(null, null));
    }
}
