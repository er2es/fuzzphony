<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\WorkerCommand;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Support\SanitizedError;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class WorkerCommandMutationsTest extends TestCase
{
    /** An idle worker waits a second between polls by default: without it a long-running worker would spin the CPU. */
    public function testTheWorkerSleepsASecondBetweenIdlePollsByDefault(): void
    {
        $command = new WorkerCommand(new Fuzzphony(self::createStub(Engine::class), new IndexRegistry([Indexes::products('queue')])));

        self::assertSame(1.0, new \ReflectionProperty(WorkerCommand::class, 'idleSleep')->getValue($command));
        self::assertSame(500, new \ReflectionProperty(WorkerCommand::class, 'batchSize')->getValue($command));
    }

    public function testOnlyTheQueueModeIndexesAreWorkedOffEvenWhenAManualOneComesFirst(): void
    {
        $seen = [];
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturnCallback(static function (IndexDefinition $index, int $limit) use (&$seen): int {
            $seen[] = $index->name;

            return 0;
        });
        $manual = IndexDefinition::builder('shirts')->fromQuery('SELECT id, name FROM fz_shirt')->sync('manual')->field('name', 'A')->build();
        $tester = new CommandTester(new WorkerCommand(new Fuzzphony($engine, new IndexRegistry([$manual, Indexes::products('queue')]))));

        $status = $tester->execute(['--once' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['products'], $seen);
    }

    public function testTheCommandExitsNonZeroAfterFiveConnectionFailuresInARow(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willThrowException(new EngineFailure('queue', 0, new SanitizedError(\PDOException::class, '08006')));
        $now = 0.0;
        $clock = static function () use (&$now): float {
            return $now += 10_000.0; // every back-off is over by the next cycle
        };
        $tester = new CommandTester(new WorkerCommand(new Fuzzphony($engine, new IndexRegistry([Indexes::products('queue')])), idleSleep: 0.0, clock: $clock));

        $status = $tester->execute([], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('The database connection kept failing; exiting so that a supervisor restarts the worker.', $tester->getErrorOutput());
    }
}
