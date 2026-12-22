<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\Command;

use Fuzzphony\Bundle\Command\SearchCommand;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Query\SearchQuery;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\Access;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Search\SearchGate;
use Fuzzphony\Core\Search\SearchGuard;
use Fuzzphony\Core\Search\SearchResult;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** fuzzphony:search: who a completion is made as, and options handed over by programmatic callers. */
final class SearchCommandActorMutationTest extends TestCase
{
    private ?Actor $seen = null;
    private ?SearchQuery $query = null;

    private function tester(): CommandTester
    {
        $guard = new class ($this) implements SearchGuard {
            public function __construct(private readonly SearchCommandActorMutationTest $test) {}

            #[\Override]
            public function check(IndexDefinition $index, Actor $actor, bool $charge = true): Access
            {
                $this->test->seen($actor);

                return Access::all();
            }
        };
        $engine = self::createStub(Engine::class);
        $engine->method('suggestWords')->willReturn([]);
        $engine->method('search')->willReturnCallback(function (IndexDefinition $index, SearchQuery $query): SearchResult {
            $this->query = $query;

            return new SearchResult([], 0, false, 1.0, false, [], 10, 0, 'mouse', null, []);
        });

        return new CommandTester(new SearchCommand(new Fuzzphony($engine, new IndexRegistry([Indexes::products('manual')]), new SearchGate(guards: [$guard]))));
    }

    /** @internal called by the recording guard */
    public function seen(Actor $actor): void
    {
        $this->seen = $actor;
    }

    /** @return iterable<string, array{array<string, string>, string|null, string|null}> */
    public static function actors(): iterable
    {
        yield 'a tenant' => [['--tenant' => '7'], '7', null];
        yield 'a user' => [['--user' => 'alice'], null, 'alice'];
        yield 'both' => [['--tenant' => '7', '--user' => 'alice'], '7', 'alice'];
        yield 'neither' => [[], null, null];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('actors')]
    public function testACompletionIsMadeAsTheActorTheOptionsName(array $options, ?string $tenant, ?string $user): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['index' => 'products', 'query' => 'wireless hea', '--complete' => true, ...$options], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertNotNull($this->seen);
        self::assertSame($tenant, $this->seen->tenant);
        self::assertSame($user, $this->seen->user);
    }

    public function testAFilterGivenAsASingleStringIsParsed(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['index' => 'products', 'query' => 'mouse', '--where' => 'price=100'], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertNotNull($this->query);
        self::assertCount(1, $this->query->conditions);
        self::assertSame('price', $this->query->conditions[0]->filter);
    }

    public function testAThresholdGivenAsASingleStringIsParsed(): void
    {
        $tester = $this->tester();

        $tester->execute(['index' => 'products', 'query' => 'mouse', '--threshold' => 'limits.candidates=500'], ['interactive' => false]);

        self::assertNotNull($this->query);
        self::assertSame(['limits' => ['candidates' => 500]], $this->query->thresholdOverrides);
    }

    public function testOnlyTheFirstDotSeparatesTheThresholdGroupFromTheOption(): void
    {
        $tester = $this->tester();

        $tester->execute(['index' => 'products', 'query' => 'mouse', '--threshold' => ['typo.mode.extra=1']], ['interactive' => false]);

        self::assertStringContainsString('mode.extra', $tester->getDisplay(true));
    }

    public function testNumericKindNamesAreCoercedToStrings(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['index' => 'products', 'query' => 'mouse', '--kind' => [5]], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('single source', $tester->getDisplay(true));
    }
}
