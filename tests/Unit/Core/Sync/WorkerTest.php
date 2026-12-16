<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Sync;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Exception\RebuildAlreadyRunning;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\Worker;
use Fuzzphony\Tests\Fixtures\Indexes;
use Fuzzphony\Tests\Unit\Core\Observability\RecordingMetricsCollector;
use PHPUnit\Framework\TestCase;

final class WorkerTest extends TestCase
{
    public function testRunOnceDrainsEachIndexUntilItsQueueIsEmpty(): void
    {
        $products = Indexes::products();
        $other = Indexes::products('queue', 'fz_other');
        $other = $other->withName('other');

        // Each index's queue yields exactly one non-empty batch, then reports empty.
        $remaining = [$products->name => 2, $other->name => 3];
        $engine = $this->createMock(Engine::class);
        $engine->expects(self::exactly(4))->method('processQueue')->willReturnCallback(static function (IndexDefinition $index) use (&$remaining): int {
            $processed = $remaining[$index->name];
            $remaining[$index->name] = 0;

            return $processed;
        });

        $total = new Worker($engine)->runOnce([$products, $other], 100);

        self::assertSame(5, $total);
    }

    public function testARequestedRebuildRunsFirstAndCountsAsOneItem(): void
    {
        $index = Indexes::products();
        $calls = [];
        $engine = $this->createMock(Engine::class);
        $engine->method('rebuildRequested')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'requested';

            return true;
        });
        $engine->expects(self::once())->method('beginRebuild')->with($index, false)->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'rebuild';

            return true;
        });
        $engine->expects(self::once())->method('sourceIds')->with($index, null, 5_000)->willReturn([]);
        // the TRUNCATE established that the rows are gone: an empty source empties the index (pruneEmpty)
        $engine->expects(self::once())->method('finishRebuild');
        $engine->expects(self::never())->method('abortRebuild');
        $engine->expects(self::never())->method('recordRebuildFailure');
        $engine->method('processQueue')->willReturnCallback(static function () use (&$calls): int {
            $calls[] = 'queue';

            return 0;
        });

        self::assertSame(1, new Worker($engine)->runOnce([$index]));
        self::assertSame(['requested', 'rebuild', 'queue'], $calls);
    }

    public function testAFailedRebuildOfOneSourceIsCountedWithThatSource(): void
    {
        $site = IndexDefinition::builder('site')
            ->sourceFromTable('item', 'item_t')
            ->sourceFromTable('note', 'note_t')
            ->field('title', 'A')
            ->sync('manual')
            ->build();
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(false);
        $engine->method('rebuildRequestedSources')->willReturn(['note']);
        $engine->method('beginRebuild')->willThrowException(new \RuntimeException('boom'));
        $metrics = new RecordingMetricsCollector();

        self::assertSame(0, new Worker($engine, static fn(): float => 0.0, $metrics)->runOnce([$site]));

        $failures = array_values(array_filter($metrics->calls, static fn(array $c): bool => $c[1] === 'fuzzphony.worker.source_rebuild_failures'));
        self::assertSame([['increment', 'fuzzphony.worker.source_rebuild_failures', 1.0, ['index' => 'site', 'source' => 'note']]], $failures);
    }

    public function testARebuildAnotherRunHoldsIsLeftForTheNextCycle(): void
    {
        $engine = $this->createMock(Engine::class);
        $engine->method('rebuildRequested')->willReturn(true);
        $engine->expects(self::exactly(2))->method('beginRebuild')->willThrowException(new RebuildAlreadyRunning('A rebuild of "products" is already running.'));
        $engine->expects(self::never())->method('recordRebuildFailure');
        $engine->expects(self::exactly(3))->method('processQueue')->willReturnOnConsecutiveCalls(4, 0, 0);
        $worker = new Worker($engine, static fn(): float => 0.0);

        self::assertSame(4, $worker->runOnce([Indexes::products()]));
        self::assertSame([], $worker->rebuildFailures(), 'not a failure');
        self::assertSame(0, $worker->runOnce([Indexes::products()]), 'tried again right away: no back-off');
    }

    public function testAFailedRebuildIsRecordedAndTheWorkerCarriesOn(): void
    {
        $products = Indexes::products();
        $other = Indexes::products()->withName('other');
        $failure = new EngineFailure('the swap could not lock');
        $engine = $this->createMock(Engine::class);
        $engine->method('rebuildRequested')->willReturnCallback(static fn(IndexDefinition $index): bool => $index === $products);
        $engine->method('beginRebuild')->willReturn(true);
        $engine->method('sourceIds')->willReturn([]);
        $engine->method('finishRebuild')->willThrowException($failure);
        $engine->expects(self::once())->method('abortRebuild')->with($products, true);
        $engine->expects(self::once())->method('recordRebuildFailure')->with($products, 'the swap could not lock');
        $queues = [];
        $engine->method('processQueue')->willReturnCallback(static function (IndexDefinition $index) use (&$queues): int {
            $queues[] = $index->name;

            return 0;
        });
        $worker = new Worker($engine);

        self::assertSame(0, $worker->runOnce([$products, $other]));
        self::assertSame(['products', 'other'], $queues, "the index's queued ids and the other indexes still sync");
        self::assertSame(['products' => $failure], $worker->rebuildFailures());
    }

    public function testAnyOtherInvalidArgumentIsAFailureToo(): void
    {
        $engine = $this->createMock(Engine::class);
        $engine->method('rebuildRequested')->willReturn(true);
        $engine->method('beginRebuild')->willThrowException($failure = new InvalidArgument('Batch size must be >= 1.'));
        $engine->expects(self::once())->method('recordRebuildFailure');
        $worker = new Worker($engine);

        $worker->runOnce([Indexes::products()]);
        self::assertSame(['products' => $failure], $worker->rebuildFailures());
    }

    public function testAFailureThatCannotBeRecordedIsStillReported(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(true);
        $engine->method('beginRebuild')->willThrowException($failure = new EngineFailure('no source'));
        $engine->method('recordRebuildFailure')->willThrowException(new EngineFailure('no meta columns'));
        $worker = new Worker($engine);

        self::assertSame(0, $worker->runOnce([Indexes::products()]));
        self::assertSame(['products' => $failure], $worker->rebuildFailures(), "the rebuild's failure, not the record's");
    }

    public function testARebuildThatFailsOnTheDataWaitsTheLongestBackOffAtOnce(): void
    {
        $now = 1_000.0;
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(true);
        $attempts = 0;
        $engine->method('beginRebuild')->willReturnCallback(static function () use (&$attempts): bool {
            ++$attempts;
            $driver = new \PDOException('invalid input syntax');
            $driver->errorInfo = ['22P02', 7, 'invalid input syntax'];

            throw EngineFailure::wrap('refresh', $driver);
        });
        $worker = new Worker($engine, static function () use (&$now): float {
            return $now;
        });

        $worker->runOnce([Indexes::products()]);
        $now = 1_000.0 + 3_599.0;
        $worker->runOnce([Indexes::products()]);
        self::assertSame(1, $attempts, 'a bad row is not retried every minute');
        $now = 1_000.0 + 3_600.0;
        $worker->runOnce([Indexes::products()]);
        self::assertSame(2, $attempts);
    }

    public function testAFailedRebuildIsTriedAgainAfterABackOffThatDoublesUpToAnHour(): void
    {
        $now = 1_000.0;
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(true);
        $attempts = 0;
        $engine->method('beginRebuild')->willReturnCallback(static function () use (&$attempts): bool {
            if (++$attempts <= 10) { // the first ten attempts fail
                throw new EngineFailure('down');
            }

            return true;
        });
        $engine->method('sourceIds')->willReturn([]);
        $worker = new Worker($engine, static function () use (&$now): float {
            return $now;
        });
        $attemptsAt = static function (float $at) use (&$now, $worker, &$attempts): int {
            $now = $at;
            $worker->runOnce([Indexes::products()]);

            return $attempts;
        };

        self::assertSame(1, $attemptsAt(1_000.0));
        self::assertSame(1, $attemptsAt(1_059.9), '60 s after the first failure');
        self::assertSame([], $worker->rebuildFailures(), 'nothing failed in a cycle that skipped the job');
        self::assertSame(2, $attemptsAt(1_060.0));
        self::assertSame(2, $attemptsAt(1_179.9), '120 s after the second');
        self::assertSame(3, $attemptsAt(1_180.0));
        $at = 1_180.0;
        foreach ([240, 480, 960, 1_920, 3_600, 3_600, 3_600] as $i => $delay) {
            self::assertSame(3 + $i, $attemptsAt($at + $delay - 0.1), sprintf('waits %d s', $delay));
            self::assertSame(4 + $i, $attemptsAt($at += $delay));
        }
        self::assertSame(11, $attemptsAt($at += 3_600), 'succeeds');
        self::assertSame(12, $attemptsAt($at), 'a success resets the back-off');
    }

    public function testAQueueThatFailsDoesNotStopTheOtherIndexesAndIsTriedAgainAfterABackOff(): void
    {
        $failing = Indexes::products();
        $other = Indexes::products()->withName('other');
        $now = 1_000.0;
        $calls = ['products' => 0, 'other' => 0];
        $left = new \ArrayObject(['other' => 3]);
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturnCallback(static function (IndexDefinition $index) use (&$calls, $left): int {
            ++$calls[$index->name];
            if ($index->name === 'products') {
                throw new EngineFailure('the batch cannot be built');
            }
            $processed = Coerce::int($left['other']);
            $left['other'] = 0;

            return $processed;
        });
        $metrics = new RecordingMetricsCollector();
        $worker = new Worker($engine, static function () use (&$now): float {
            return $now;
        }, $metrics);

        self::assertSame(3, $worker->runOnce([$failing, $other]), 'the second index is processed although the first always fails');
        self::assertSame(['products' => 1, 'other' => 2], $calls);
        self::assertArrayHasKey('products', $worker->queueFailures());
        self::assertSame('the batch cannot be built', $worker->queueFailures()['products']->getMessage());
        self::assertSame([], $worker->rebuildFailures());

        // after a restart of the supervisor the same order must not starve the other index again
        $left['other'] = 2;
        $now = 1_059.9;
        self::assertSame(2, $worker->runOnce([$failing, $other]));
        self::assertSame(1, $calls['products'], 'inside the back-off the failing queue is left alone');
        self::assertSame([], $worker->queueFailures(), 'not tried, not a failure of this cycle');

        $now = 1_060.0;
        $worker->runOnce([$failing, $other]);
        self::assertSame(2, $calls['products'], 'tried again after 60 s');
        $now = 1_060.0 + 119.9;
        $worker->runOnce([$failing, $other]);
        self::assertSame(2, $calls['products'], 'the second wait is 120 s');
        $now = 1_060.0 + 120.0;
        $worker->runOnce([$failing, $other]);
        self::assertSame(3, $calls['products']);
    }

    public function testAQueueThatWorksAgainLeavesTheBackOff(): void
    {
        $index = Indexes::products();
        $now = 1_000.0;
        $state = new \ArrayObject(['down' => true]);
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturnCallback(static function () use ($state): int {
            if ($state['down'] === true) {
                throw new EngineFailure('down');
            }
            $state['down'] = true; // fails again right after the one batch

            return 1;
        });
        $worker = new Worker($engine, static function () use (&$now): float {
            return $now;
        });

        $worker->runOnce([$index]);
        $state['down'] = false;
        $now = 1_060.0;
        self::assertSame(1, $worker->runOnce([$index]), 'one batch, then it fails again');
        $now = 1_060.0 + 60.0;
        $before = $worker->queueFailures();
        self::assertNotSame([], $before);
        $worker->runOnce([$index]);
        self::assertNotSame([], $worker->queueFailures(), 'the back-off was reset by the success: 60 s, not 120 s');
    }

    public function testRunStopsAfterATimeLimitEvenWithWorkStillPending(): void
    {
        $index = Indexes::products();
        $engine = self::createStub(Engine::class);
        // Always report 3 processed then 0 (queue "drained" per runOnce call) so runOnce()'s
        // internal loop terminates but run()'s outer loop would otherwise continue forever.
        $engine->method('processQueue')->willReturnOnConsecutiveCalls(3, 0);

        $cycles = [];
        $total = new Worker($engine)->run(
            [$index],
            100,
            idleSleepSeconds: 0.01,
            timeLimitSeconds: 0,
            onCycle: function (int $processed) use (&$cycles): void {
                $cycles[] = $processed;
            },
        );

        self::assertSame(3, $total);
        self::assertSame([3], $cycles, 'the time limit (0s) must stop the loop right after the first cycle');
    }

    public function testRunSleepsWhenIdleAndStopsGracefullyMidCycle(): void
    {
        $index = Indexes::products();
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturn(0); // queue always empty: every cycle is "idle"

        $worker = new Worker($engine);
        $cycles = 0;
        $total = $worker->run(
            [$index],
            100,
            idleSleepSeconds: 0.001,
            timeLimitSeconds: null,
            onCycle: function (int $processed) use (&$cycles, $worker): void {
                $cycles++;
                // Simulate a signal handler calling stop() mid-run: the loop must finish the
                // current cycle (including the idle sleep) and then exit on its own.
                $worker->stop();
            },
        );

        self::assertSame(0, $total);
        self::assertSame(1, $cycles, 'stop() must end the loop after exactly one more cycle');
    }

    public function testRunOnceGaugesTheQueueDepthBeforeDraining(): void
    {
        $products = Indexes::products();
        $metrics = new RecordingMetricsCollector();
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(false);
        $engine->method('queueSize')->willReturn(5);
        $engine->method('processQueue')->willReturnOnConsecutiveCalls(5, 0);

        new Worker($engine, metrics: $metrics)->runOnce([$products]);

        $gauges = array_values(array_filter($metrics->calls, static fn(array $c): bool => $c[1] === 'fuzzphony.queue.depth'));
        self::assertSame([['gauge', 'fuzzphony.queue.depth', 5.0, ['index' => 'products']]], $gauges);
    }

    public function testTheGaugesCountingRowsAreSampledAtMostEveryFifteenSecondsPerIndex(): void
    {
        $products = Indexes::products();
        $metrics = new RecordingMetricsCollector();
        $now = 100.0;
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(false);
        $engine->method('queueSize')->willReturn(5);
        $engine->method('processQueue')->willReturn(0);
        $worker = new Worker($engine, metrics: $metrics, clock: static function () use (&$now): float {
            return $now;
        });

        $count = static fn(): int => count(array_filter($metrics->calls, static fn(array $c): bool => $c[1] === 'fuzzphony.queue.depth'));
        $worker->runOnce([$products]);
        $now = 114.0;
        $worker->runOnce([$products]);
        self::assertSame(1, $count(), 'a second cycle within 15 s reads no counts');
        $now = 115.0;
        $worker->runOnce([$products]);
        self::assertSame(2, $count());
    }

    public function testRunOnceIncrementsProcessedByTheTotalDrained(): void
    {
        $products = Indexes::products();
        $metrics = new RecordingMetricsCollector();
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(false);
        $engine->method('queueSize')->willReturn(0);
        $engine->method('processQueue')->willReturnOnConsecutiveCalls(3, 2, 0);

        new Worker($engine, metrics: $metrics)->runOnce([$products]);

        $processed = array_values(array_filter($metrics->calls, static fn(array $c): bool => $c[1] === 'fuzzphony.queue.processed'));
        self::assertSame([['increment', 'fuzzphony.queue.processed', 5.0, ['index' => 'products']]], $processed);
    }

    public function testRunOnceEmitsNoProcessedCounterWhenNothingWasQueued(): void
    {
        $products = Indexes::products();
        $metrics = new RecordingMetricsCollector();
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(false);
        $engine->method('queueSize')->willReturn(0);
        $engine->method('processQueue')->willReturn(0);

        new Worker($engine, metrics: $metrics)->runOnce([$products]);

        self::assertSame([], array_filter($metrics->calls, static fn(array $c): bool => $c[1] === 'fuzzphony.queue.processed'));
    }

    public function testAFailedRebuildIncrementsWorkerRebuildFailures(): void
    {
        $products = Indexes::products();
        $metrics = new RecordingMetricsCollector();
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildRequested')->willReturn(true);
        $engine->method('beginRebuild')->willThrowException(new InvalidArgument('Batch size must be >= 1.'));
        $engine->method('queueSize')->willReturn(0);
        $engine->method('processQueue')->willReturn(0);

        new Worker($engine, metrics: $metrics)->runOnce([$products]);

        self::assertContains(['increment', 'fuzzphony.worker.rebuild_failures', 1.0, ['index' => 'products']], $metrics->calls);
    }

    public function testRunOnceStopsWhenStopIsCalledWhileAnIndexIsStillBusy(): void
    {
        $worker = null;
        $calls = 0;
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturnCallback(static function () use (&$worker, &$calls): int {
            if (++$calls === 2) {
                self::assertInstanceOf(Worker::class, $worker);
                $worker->stop();
            }
            if ($calls > 100) {
                throw new \LogicException('runOnce() ignored stop().');
            }

            return 7;
        });
        $worker = new Worker($engine);

        self::assertSame(14, $worker->runOnce([Indexes::products(), Indexes::products()->withName('other')]));
        self::assertSame(2, $calls, 'the other index is skipped once stop() was called');
    }

    public function testAStopInTheLaterPassesEndsTheDrainAtOnceAndAFailingQueueIsCounted(): void
    {
        $a = Indexes::products();
        $b = Indexes::products()->withName('other');
        $worker = null;
        $calls = ['products' => 0, 'other' => 0];
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturnCallback(static function (IndexDefinition $index) use (&$worker, &$calls): int {
            ++$calls[$index->name];
            if ($index->name === 'products' && $calls['products'] === 11) {
                self::assertInstanceOf(Worker::class, $worker);
                $worker->stop(); // the first batch of the second pass
            }
            if (array_sum($calls) > 100) {
                throw new \LogicException('runOnce() ignored stop().');
            }

            return 1;
        });
        $worker = new Worker($engine);

        $worker->runOnce([$a, $b]);

        self::assertSame(['products' => 11, 'other' => 10], $calls, 'ten batches each in the first pass, then the stop ends the drain before the other index has its second turn');
    }

    public function testTheDeadlineEndsTheDrainOfTheOtherIndexesToo(): void
    {
        $a = Indexes::products();
        $b = Indexes::products()->withName('other');
        $now = 100.0;
        $calls = ['products' => 0, 'other' => 0];
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturnCallback(static function (IndexDefinition $index) use (&$now, &$calls): int {
            ++$calls[$index->name];
            $now = 110.0; // exactly the deadline once the first batch is done

            return 1;
        });
        $cycles = [];
        $worker = new Worker($engine, static function () use (&$now): float {
            return $now;
        });

        $total = $worker->run([$a, $b], 10, 0.0, 10, static function (int $processed) use (&$cycles): void {
            $cycles[] = $processed;
        });

        self::assertSame(['products' => 1, 'other' => 0], $calls, 'a clock that reached the deadline stops the cycle after the batch in progress');
        self::assertSame(1, $total);
        self::assertSame([1], $cycles);
    }

    public function testARunWhoseClockStandsAtTheDeadlineEndsAfterOneCycle(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturn(0);
        $worker = new Worker($engine, static fn(): float => 50.0);
        $cycles = 0;

        $worker->run([Indexes::products()], 10, 0.0, 0, static function () use (&$cycles, $worker): void {
            if (++$cycles >= 3) {
                $worker->stop(); // a safety net: the loop must not need it
            }
        });

        self::assertSame(1, $cycles);
    }

    public function testAnIdleRunSleepsAboutASecondByDefault(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturn(0);
        $worker = new Worker($engine);

        $start = microtime(true);
        $worker->run([Indexes::products()], onCycle: static function () use ($worker): void {
            $worker->stop();
        });

        self::assertGreaterThan(0.9, microtime(true) - $start, 'the default idle sleep is one second');
    }

    public function testAFailingQueueIsCountedPerIndex(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willThrowException(new EngineFailure('no'));
        $metrics = new RecordingMetricsCollector();

        new Worker($engine, metrics: $metrics)->runOnce([Indexes::products()]);

        self::assertContains(['increment', 'fuzzphony.worker.queue_failures', 1.0, ['index' => 'products']], $metrics->calls);
    }

    public function testARunCycleLooksForRequestedRebuildsEvenWhileAnIndexIsAlwaysBusy(): void
    {
        $a = Indexes::products();
        $b = $a->withName('b');
        $cycles = 0;
        $asked = [];
        $engine = self::createStub(Engine::class);
        $engine->method('processQueue')->willReturnCallback(static function (IndexDefinition $index): int {
            return $index->name === 'products' ? 3 : 0;
        });
        $engine->method('rebuildRequested')->willReturnCallback(static function (IndexDefinition $index) use (&$asked): bool {
            $asked[] = $index->name;

            return false;
        });
        $worker = new Worker($engine);

        $worker->run([$a, $b], 10, 0.0, null, static function () use (&$cycles, $worker): void {
            if (++$cycles === 3) {
                $worker->stop();
            }
        });

        self::assertSame(['products', 'b', 'products', 'b', 'products', 'b'], $asked, 'every cycle visits every index although "products" never runs dry');
    }
}
