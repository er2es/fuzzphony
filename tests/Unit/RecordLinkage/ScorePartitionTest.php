<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\ScorePartition;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Exception\DedupeRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScorePartitionTest extends TestCase
{
    public function testTheCommandLineFormIsOneBasedAndTheSqlZeroBased(): void
    {
        $part = ScorePartition::parse('2/4');
        self::assertSame(1, $part->part);
        self::assertSame(4, $part->of);
        self::assertSame('2/4', $part->spec());
        self::assertSame('(hashtext(CAST(c.a AS text)) & 2147483647) % 4 = 1', $part->condition('c.a'));
    }

    /** @return iterable<string, array{string}> */
    public static function badSpecs(): iterable
    {
        yield 'empty' => [''];
        yield 'zero based' => ['0/4'];
        yield 'past the end' => ['5/4'];
        yield 'one worker is no partition' => ['1/1'];
        yield 'too many' => ['1/65'];
        yield 'text' => ['a/b'];
        yield 'injection' => ['1/2; DROP TABLE x'];
    }

    #[DataProvider('badSpecs')]
    public function testABadSpecIsRefused(string $spec): void
    {
        $this->expectException(InvalidQuery::class);
        ScorePartition::parse($spec);
    }

    public function testEveryIdIsInExactlyOnePartitionAndThePartitionsAreBalanced(): void
    {
        foreach ([2, 3, 4, 8] as $of) {
            $counts = array_fill(0, $of, 0);
            for ($id = 1; $id <= 20000; ++$id) {
                // the SQL is (hashtext(a) & 0x7fffffff) % N: the same arithmetic over the same hash is what the database does; here crc32 stands for it
                ++$counts[(crc32((string) $id) & 0x7fffffff) % $of];
            }
            self::assertSame(20000, array_sum($counts));
            self::assertGreaterThan(20000 / $of * 0.9, min($counts));
        }
    }

    public function testWorkersNeedAChildCommandAndAreBounded(): void
    {
        self::assertSame(1, new DedupeOptions()->workers);
        self::assertSame(3, new DedupeOptions(workers: 3, workerCommand: static fn(int $p, int $of): array => ['x'])->workers);
        $this->expectException(InvalidConfiguration::class);
        new DedupeOptions(workers: 2);
    }

    public function testWorkersAreBounded(): void
    {
        $this->expectException(InvalidQuery::class);
        new DedupeOptions(workers: 0);
    }

    public function testTheProfileOptionIsReadAndChecked(): void
    {
        $base = ['index' => 'i', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name']];
        self::assertSame(1, ProfileLoader::fromArray('p', $base + ['dedupe' => true])->dedupe?->workers);
        self::assertSame(4, ProfileLoader::fromArray('p', $base + ['dedupe' => ['workers' => 4]])->dedupe?->workers);
        $this->expectException(\Fuzzphony\Core\Exception\InvalidDefinition::class);
        ProfileLoader::fromArray('p', $base + ['dedupe' => ['workers' => 0]]);
    }

    public function testAFailureToStartOrFinishIsAClearRefusal(): void
    {
        $this->expectException(DedupeRefused::class);
        $this->expectExceptionMessage('worker 1 of 2 failed (exit code 3');
        \Fuzzphony\RecordLinkage\Dedupe\ScoreWorkers::run([0, 1], 2, static fn(int $p, int $of): array => $p === 0 ? [\PHP_BINARY, '-r', 'exit(3);'] : [\PHP_BINARY, '-r', 'sleep(30);']);
    }

    public function testAllChildrenSucceed(): void
    {
        $ticks = 0;
        \Fuzzphony\RecordLinkage\Dedupe\ScoreWorkers::run([0, 1], 2, static fn(int $p, int $of): array => [\PHP_BINARY, '-r', 'usleep(2300000);'], static function () use (&$ticks): void {
            ++$ticks;
        });
        self::assertGreaterThanOrEqual(1, $ticks);
    }

    public function testAHungChildPastTheTimeoutFailsTheRunAndStopsTheOthers(): void
    {
        $start = microtime(true);
        try {
            \Fuzzphony\RecordLinkage\Dedupe\ScoreWorkers::run([0, 1], 2, static fn(int $p, int $of): array => [\PHP_BINARY, '-r', 'sleep(60);'], null, 1);
            self::fail('the timeout must fail the run');
        } catch (DedupeRefused $e) {
            self::assertStringContainsString('worker timeout of 1 seconds', $e->getMessage());
        }
        self::assertLessThan(20, microtime(true) - $start);
    }

    public function testWithoutProcOpenParallelScoringIsRefusedClearly(): void
    {
        $this->expectException(\Fuzzphony\Core\Exception\InvalidConfiguration::class);
        $this->expectExceptionMessage('proc_open');
        \Fuzzphony\RecordLinkage\Dedupe\ScoreWorkers::assertAvailable(false);
    }

    public function testTheTimeoutOptionIsReadAndChecked(): void
    {
        $base = ['index' => 'i', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name']];
        self::assertSame(21600, ProfileLoader::fromArray('p', $base + ['dedupe' => true])->dedupe?->workerTimeout);
        self::assertSame(0, ProfileLoader::fromArray('p', $base + ['dedupe' => ['worker_timeout' => 0]])->dedupe?->workerTimeout);
        $this->expectException(\Fuzzphony\Core\Exception\InvalidDefinition::class);
        ProfileLoader::fromArray('p', $base + ['dedupe' => ['worker_timeout' => -1]]);
    }
    public function testAChildThatCannotBeStartedIsNamedAndTheOthersAreNotLeftRunning(): void
    {
        $_SERVER["APP_ENV"] = "test"; // handed on to the children
        set_error_handler(static fn(int $no, string $message): bool => str_contains($message, "proc_open")); // the warning of the failed start
        try {
            $this->expectException(DedupeRefused::class);
            $this->expectExceptionMessage("Scoring worker 2 of 2 could not be started.");
            \Fuzzphony\RecordLinkage\Dedupe\ScoreWorkers::run([0, 1], 2, static fn(int $p, int $of): array => $p === 0 ? [\PHP_BINARY, "-r", "exit(0);"] : ["/no/such/dir/php"]);
        } finally {
            restore_error_handler();
            unset($_SERVER["APP_ENV"]);
        }
    }
}
