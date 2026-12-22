<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\ReindexCommand;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** fuzzphony:reindex: the resume hint of a failed run, the --source option, the vocabulary failure and the metrics. */
final class ReindexCommandResumeMutationTest extends TestCase
{
    private function tester(Engine $engine, IndexDefinition ...$indexes): CommandTester
    {
        return new CommandTester(new ReindexCommand(new Fuzzphony($engine, new IndexRegistry($indexes !== [] ? $indexes : [Indexes::products()]))));
    }

    public function testBothResumeFlagsAreNamedInTheOrderTheyAreAppliedAndTheCompositeIdIsShellQuoted(): void
    {
        $lines = IndexDefinition::builder('lines')->fromTable('order_line', ['order_id', 'line_no'])->sync('queue')->field('note', 'A')->build();
        $engine = self::createStub(Engine::class);
        $engine->method('beginRebuild')->willReturn(false);
        $engine->method('sourceIds')->willReturnOnConsecutiveCalls(["o'1|2", "o'1|3"], ["o'2|1", "o'2|2"]);
        $engine->method('refresh')->willReturnOnConsecutiveCalls(2, self::throwException(new EngineFailure('refresh failed')));
        $tester = $this->tester($engine, $lines);

        $status = $tester->execute(['--batch' => '2', '--in-place' => true, '--no-prune' => true], ['interactive' => false]);

        $display = $tester->getDisplay(true);
        self::assertSame(Command::FAILURE, $status, $display);
        self::assertStringContainsString("last id o'1|3 (resume: --in-place --no-prune --from='o'\\''1|3')", $display);
        self::assertStringContainsString("  Resume it: bin/console fuzzphony:reindex lines --in-place --no-prune --from='o'\\''1|3'\n", $display);
    }

    public function testASourceTogetherWithInPlaceIsRefusedWithTheReason(): void
    {
        $tester = $this->tester(self::createStub(Engine::class));

        $status = $tester->execute(['--source' => 'person', '--in-place' => true], ['interactive' => false]);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString('--source rebuilds one source in place by itself: it cannot be combined with --vocabulary or --in-place.', preg_replace('/\s+/', ' ', $tester->getDisplay(true)) ?? '');
    }

    public function testAnEmptySourceOptionMeansNoSource(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('beginRebuild')->willReturn(true);
        $engine->method('sourceIds')->willReturn([]);
        $tester = $this->tester($engine);

        $status = $tester->execute(['--source' => ''], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringNotContainsString('has no source', $tester->getDisplay(true));
        self::assertStringContainsString('Reindexing "products"' . "\n", $tester->getDisplay(true));
    }

    public function testAnIndexWithoutTheSourceIsSkippedAndTheNextOneStillRuns(): void
    {
        $multi = IndexDefinition::builder('mixed')
            ->source('person', 'SELECT id, name FROM person')
            ->source('company', 'SELECT id, name FROM company')
            ->field('name', 'A')
            ->sync('manual')
            ->build();
        $refreshed = [];
        $engine = self::createStub(Engine::class);
        $engine->method('sourceIds')->willReturnCallback(static function (IndexDefinition $index) use (&$refreshed): array {
            $refreshed[] = $index->name;

            return [];
        });
        $engine->method('beginRebuild')->willReturn(false);
        $tester = $this->tester($engine, Indexes::products(), $multi);

        $status = $tester->execute(['--source' => 'company'], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay(true));
        self::assertStringContainsString('"products" has no source "company" (a single-source index): skipped.', $tester->getDisplay(true));
        self::assertContains('mixed', $refreshed, 'the index after the skipped one is still reindexed');
    }

    public function testAFailingVocabularyRebuildEndsTheRunWithTheReason(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('rebuildVocabulary')->willThrowException(new EngineFailure('the vocabulary table is missing'));
        $tester = $this->tester($engine, IndexDefinition::builder('people')->fromTable('people')->field('name', 'A', fuzzy: true)->build(), IndexDefinition::builder('other')->fromTable('other')->field('name', 'A', fuzzy: true)->build());

        $status = $tester->execute(['--vocabulary' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('the vocabulary table is missing', $tester->getDisplay(true));
        self::assertStringNotContainsString('Reindexing "other"', $tester->getDisplay(true), 'the first failure ends the run');
    }

    public function testEachSourceOfAMultiSourceReindexIsCountedByIndexAndSource(): void
    {
        $multi = IndexDefinition::builder('mixed')
            ->source('person', 'SELECT id, name FROM person')
            ->source('company', 'SELECT id, name FROM company')
            ->field('name', 'A')
            ->sync('manual')
            ->build();
        $engine = self::createStub(Engine::class);
        $engine->method('beginRebuild')->willReturn(false);
        $engine->method('sourceIds')->willReturnOnConsecutiveCalls(['person:1', 'person:2', 'company:1'], []);
        $engine->method('refresh')->willReturn(3);
        $calls = [];
        $metrics = new class ($calls) implements MetricsCollector {
            /** @param list<array{string, array<string, scalar>, int}> $calls */
            public function __construct(public array &$calls) {}

            #[\Override]
            public function increment(string $event, array $labels = [], int $by = 1): void
            {
                $this->calls[] = [$event, $labels, $by];
            }

            #[\Override]
            public function observe(string $event, float $value, array $labels = []): void {}

            #[\Override]
            public function gauge(string $event, float $value, array $labels = []): void {}
        };
        $tester = new CommandTester(new ReindexCommand(new Fuzzphony($engine, new IndexRegistry([$multi])), $metrics));

        $status = $tester->execute(['--in-place' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay(true));
        self::assertSame([
            ['fuzzphony.reindex.documents', ['index' => 'mixed', 'source' => 'person'], 2],
            ['fuzzphony.reindex.documents', ['index' => 'mixed', 'source' => 'company'], 1],
        ], $calls);
    }

    public function testAMultiSourceIndexWithoutTheSourceNamesItsSources(): void
    {
        $multi = IndexDefinition::builder('mixed')->source('person', 'SELECT id, name FROM person')->source('company', 'SELECT id, name FROM company')->field('name', 'A')->sync('manual')->build();
        $tester = $this->tester(self::createStub(Engine::class), $multi);

        $status = $tester->execute(['--source' => 'vendor'], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('"mixed" has no source "vendor" (its sources: person, company): skipped.', $tester->getDisplay(true));
    }

    public function testAMalformedCompositeFromIsRefusedBeforeAnythingRuns(): void
    {
        $lines = IndexDefinition::builder('lines')->fromTable('order_line', ['order_id', 'line_no'])->sync('queue')->field('note', 'A')->build();
        $engine = self::createStub(Engine::class);
        $engine->method('sourceIds')->willReturnCallback(static fn(): array => throw new \LogicException('the engine must not be asked'));
        $tester = $this->tester($engine, $lines);

        $status = $tester->execute(['--from' => 'not-a-key'], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('--from for "lines":', $tester->getDisplay(true));
    }

    public function testACompositeFromIsHandedOverAsItsCanonicalText(): void
    {
        $lines = IndexDefinition::builder('lines')->fromTable('order_line', ['order_id', 'line_no'])->sync('queue')->field('note', 'A')->build();

        self::assertSame(['lines' => '7|3'], $this->resumedFrom('lines', '7|3', $lines));
    }

    public function testASimpleFromIsHandedOverAsATypedId(): void
    {
        self::assertSame(['products' => 12], $this->resumedFrom('products', '12', Indexes::products()));
    }

    /** @return array<string, int|string|null> what the engine was asked to resume after, per index */
    private function resumedFrom(string $index, string $from, IndexDefinition $definition): array
    {
        $resumed = [];
        $engine = self::createStub(Engine::class);
        $engine->method('beginRebuild')->willReturn(false);
        $engine->method('sourceIds')->willReturnCallback(static function (IndexDefinition $index, int|string|null $after) use (&$resumed): array {
            $resumed[$index->name] = $after;

            return [];
        });
        $this->tester($engine, $definition)->execute([$index, '--from' => $from, '--in-place' => true], ['interactive' => false]);

        return $resumed;
    }

    public function testThePerSourceCountsArePrintedAfterAMultiSourceReindex(): void
    {
        $multi = IndexDefinition::builder('mixed')->source('person', 'SELECT id, name FROM person')->source('company', 'SELECT id, name FROM company')->field('name', 'A')->sync('manual')->build();
        $engine = self::createStub(Engine::class);
        $engine->method('beginRebuild')->willReturn(false);
        $engine->method('sourceIds')->willReturnOnConsecutiveCalls(['person:1', 'person:2', 'company:1'], []);
        $engine->method('refresh')->willReturn(3);
        $tester = $this->tester($engine, $multi);

        $tester->execute(['--in-place' => true], ['interactive' => false]);

        self::assertStringContainsString("  source \"person\": 2 documents\n  source \"company\": 1 documents\n", $tester->getDisplay(true));
    }
}
