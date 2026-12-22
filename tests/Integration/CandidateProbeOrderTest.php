<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Query\QueryParser;
use Fuzzphony\Core\Query\SearchQuery;
use Fuzzphony\Core\Ranking\Thresholds;
use Fuzzphony\Core\Ranking\TypoThresholds;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\SearchSession;
use Fuzzphony\Engine\Postgres\Sql\FuzzyQueryCompiler;
use Fuzzphony\Tests\Conformance\EngineConformanceTestCase;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The typo candidate probes run from the highest similarity to the lowest. SearchSession::candidates() must return exactly what
 * the earlier loop (the probes in query order) returned, keys in query order too, and change the pg_trgm setting no more often.
 */
final class CandidateProbeOrderTest extends TestCase
{
    private InterceptingConnection $spy;
    private SearchSession $session;

    #[\Override]
    protected function setUp(): void
    {
        $connection = PostgresTestCase::connect();
        PostgresTestCase::createFixtures($connection, EngineConformanceTestCase::fixtureRows());
        $setup = new Fuzzphony(new PostgresEngine($connection), new IndexRegistry([Indexes::products('manual')]));
        $setup->schema()->apply($connection);
        $setup->reindex('products');
        $this->spy = new InterceptingConnection($connection);
        $engine = new PostgresEngine($this->spy);
        $session = new \ReflectionProperty($engine, 'session')->getValue($engine);
        self::assertInstanceOf(SearchSession::class, $session);
        $this->session = $session;
    }

    /** @return iterable<string, array{string, float|null, int, string}> */
    public static function cases(): iterable
    {
        foreach (['wireless mouze office', 'office wireles mouse', 'mose wireles', 'wireles mose offic keybord', 'mouse', 'mouze housee', 'mouze wireles -offic', 'zzzz qqqq', 'the'] as $text) {
            foreach ([null, 0.3] as $similarity) {
                foreach ([2000, 1] as $cap) {
                    foreach (['none', 'brand1', 'brand2', 'nobody'] as $scope) {
                        yield sprintf('%s | %s | cap %d | %s', $text, $similarity ?? 'by length', $cap, $scope) => [$text, $similarity, $cap, $scope];
                    }
                }
            }
        }
    }

    /**
     * The loop as it was before the order changed.
     *
     * @param list<\Fuzzphony\Core\Query\Filter\Condition> $conditions
     *
     * @return array<string, list<int|string>>
     */
    private function earlier(FuzzyQueryCompiler $fuzzy, \Fuzzphony\Core\Query\Ast\Node $root, int $cap, array $conditions): array
    {
        $candidates = [];
        foreach ($fuzzy->probes($root, $cap, [], $conditions, null) as $key => $probe) {
            $ids = array_map(static fn(array $row): int|string => is_int($row['id']) ? $row['id'] : Coerce::str($row['id']), $this->session->runProbe($probe['sql'], $probe['params'], $probe['similarity']));
            sort($ids);
            if (count($ids) <= $cap) {
                $candidates[$key] = $ids;
            }
        }

        return $candidates;
    }

    private function settings(): int
    {
        return count($this->spy->statements('WITH old')) + count($this->spy->statements('SELECT set_config'));
    }

    #[DataProvider('cases')]
    public function testTheSameCandidatesInTheSameOrderAndNoMoreSettingChanges(string $text, ?float $similarity, int $cap, string $scope): void
    {
        $conditions = match ($scope) {
            'brand1' => new SearchQuery()->where('brand_id', '=', 1)->conditions,
            'brand2' => new SearchQuery()->where('brand_id', '=', 2)->conditions,
            'nobody' => new SearchQuery()->where('brand_id', '=', 999)->conditions,
            default => [],
        };
        $fuzzy = new FuzzyQueryCompiler(Indexes::products('manual'), new Thresholds(typo: new TypoThresholds(similarity: $similarity)), new Names());
        $root = new QueryParser()->parse($text)->root;
        if ($root === null) {
            self::markTestSkipped('nothing to probe');
        }

        $this->spy->reset();
        $old = $this->session->inTransaction(fn(): array => $this->earlier($fuzzy, $root, $cap, $conditions));
        $oldSettings = $this->settings();

        $this->spy->reset();
        $new = $this->session->inTransaction(fn(): array => $this->session->candidates($fuzzy, $root, $cap, [], $conditions));
        $newSettings = $this->settings();

        self::assertSame($old, $new, 'the same candidates, keys in the order the query has its words');
        self::assertLessThanOrEqual($oldSettings, $newSettings);
    }

    public function testTheRankedStatementAfterTheProbesNeedsNoSettingChangeOfItsOwn(): void
    {
        $fuzzy = new FuzzyQueryCompiler(Indexes::products('manual'), new Thresholds(), new Names());
        $root = new QueryParser()->parse('mose wireles')->root; // the short word needs less similarity and comes first
        self::assertNotNull($root);
        $lowest = $fuzzy->lowestSimilarity($root, []);
        $ranked = fn(): mixed => $this->session->fetch('SELECT 1 AS one', [], $lowest, 'pg_trgm.word_similarity_threshold', true);

        $this->spy->reset();
        $this->session->inTransaction(function () use ($fuzzy, $root, $ranked): void {
            $this->earlier($fuzzy, $root, 2000, []);
            $ranked();
        });
        $old = $this->settings();
        $this->spy->reset();
        $this->session->inTransaction(function () use ($fuzzy, $root, $ranked): void {
            $this->session->candidates($fuzzy, $root, 2000, [], []);
            $ranked();
        });

        self::assertSame(3, $old, 'low (read and set), high, low again');
        self::assertSame(2, $this->settings(), 'high (read and set), low: the ranked statement finds it in force');
    }

    public function testWordsOfOneSimilarityShareOneStatementAndOthersKeepTheirOwn(): void
    {
        $probeStatements = fn(): int => count($this->spy->statements('SELECT s.id')) + count($this->spy->statements('SELECT 0 AS k'));
        $flat = new FuzzyQueryCompiler(Indexes::products('manual'), new Thresholds(typo: new TypoThresholds(similarity: 0.3)), new Names());
        $root = new QueryParser()->parse('wireles mouze offic')->root;
        self::assertNotNull($root);

        $this->spy->reset();
        $this->session->inTransaction(fn(): array => $this->earlier($flat, $root, 2000, []));
        self::assertSame(3, $probeStatements(), 'one statement per word before');
        $this->spy->reset();
        $this->session->inTransaction(fn(): array => $this->session->candidates($flat, $root, 2000, [], []));
        self::assertSame(1, $probeStatements(), 'one similarity, one statement');

        $byLength = new FuzzyQueryCompiler(Indexes::products('manual'), new Thresholds(), new Names());
        $this->spy->reset();
        $this->session->inTransaction(fn(): array => $this->session->candidates($byLength, $root, 2000, [], []));
        self::assertSame(2, $probeStatements(), 'the 7-letter word has its own similarity, the two 5-letter ones share one');
    }
}
