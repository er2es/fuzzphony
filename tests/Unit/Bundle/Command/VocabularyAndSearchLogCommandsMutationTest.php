<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\SearchLogForgetCommand;
use Fuzzphony\Bundle\Command\VocabularyPruneCommand;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\EngineFailure;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** fuzzphony:vocabulary:prune and fuzzphony:search-log:forget: what reaches the engine and what is printed. */
final class VocabularyAndSearchLogCommandsMutationTest extends TestCase
{
    private function fuzzy(string $name): IndexDefinition
    {
        return IndexDefinition::builder($name)->fromTable($name)->field('name', 'A', fuzzy: true)->sync('manual')->build();
    }

    public function testTheWordOptionIsARepeatableOptionThatNeedsAValue(): void
    {
        $option = new VocabularyPruneCommand(new Fuzzphony(self::createStub(Engine::class), new IndexRegistry([$this->fuzzy('people')])))->getDefinition()->getOption('word');

        self::assertTrue($option->isArray());
        self::assertTrue($option->isValueRequired());
    }

    public function testOnlyNonBlankWordsAreHandedOverAsStringsAndAnIndexWithoutFuzzyFieldsDoesNotStopTheRun(): void
    {
        $seen = [];
        $engine = self::createStub(Engine::class);
        $engine->method('pruneVocabulary')->willReturnCallback(static function (IndexDefinition $index, array $words) use (&$seen): int {
            $seen[$index->name] = $words;

            return 2;
        });
        $plain = IndexDefinition::builder('plain')->fromTable('plain')->field('name', 'A')->sync('manual')->build();
        $tester = new CommandTester(new VocabularyPruneCommand(new Fuzzphony($engine, new IndexRegistry([$plain, $this->fuzzy('people')]))));

        $status = $tester->execute(['--word' => ['zsigmond', '  ', '', 'aladar', 5]], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['people' => ['zsigmond', 'aladar', '5']], $seen);
        self::assertStringContainsString('people: 2 words removed from the vocabulary.', $tester->getDisplay(true));
        self::assertStringContainsString('[OK] Done.', $tester->getDisplay(true));
    }

    public function testAFailingPruneNamesTheIndexAndStops(): void
    {
        $engine = self::createStub(Engine::class);
        $engine->method('pruneVocabulary')->willThrowException(new EngineFailure('no vocabulary table'));
        $tester = new CommandTester(new VocabularyPruneCommand(new Fuzzphony($engine, new IndexRegistry([$this->fuzzy('people'), $this->fuzzy('other')]))));

        $status = $tester->execute([], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('people: no vocabulary table', preg_replace('/\s+/', ' ', $tester->getDisplay(true)) ?? '');
        self::assertStringNotContainsString('Done.', $tester->getDisplay(true));
    }

    private function forget(?\Throwable $throws = null): CommandTester
    {
        $engine = self::createStub(Engine::class);
        $engine->method('forgetSearchLog')->willReturnCallback(static function (?string $user, ?string $ip, ?string $query, bool $dryRun) use ($throws): int {
            if ($throws !== null) {
                throw $throws;
            }

            return $user === 'from-user' ? 3 : 9;
        });

        return new CommandTester(new SearchLogForgetCommand(new Fuzzphony($engine, new IndexRegistry([Indexes::products('manual')]))));
    }

    public function testUserWinsOverItsAliasWhenBothAreGiven(): void
    {
        $tester = $this->forget();

        $status = $tester->execute(['--user' => 'from-user', '--actor' => 'from-actor', '--format' => 'json'], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame('{"dry_run":false,"records":3}', trim($tester->getDisplay(true)));
    }

    public function testTheAliasIsUsedWhenUserIsMissing(): void
    {
        $tester = $this->forget();

        $tester->execute(['--actor' => 'from-actor', '--format' => 'json'], ['interactive' => false]);

        self::assertSame('{"dry_run":false,"records":9}', trim($tester->getDisplay(true)));
    }

    public function testAnEmptyValueIsInvalidAndSaysSo(): void
    {
        $tester = $this->forget();

        $status = $tester->execute(['--query' => ' '], ['interactive' => false]);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString('The query to forget is empty.', preg_replace('/\s+/', ' ', $tester->getDisplay(true)) ?? '');
    }

    public function testAnEngineFailureIsReportedAndFails(): void
    {
        $tester = $this->forget(new EngineFailure('the search log table is missing'));

        $status = $tester->execute(['--user' => 'u'], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('the search log table is missing', preg_replace('/\s+/', ' ', $tester->getDisplay(true)) ?? '');
    }
}
