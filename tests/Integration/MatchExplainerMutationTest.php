<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Query\Ast\Phrase;
use Fuzzphony\Core\Query\Ast\Term;
use Fuzzphony\Core\Ranking\Thresholds;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Search\MatchedWord;
use Fuzzphony\Engine\Postgres\MatchExplainer;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use PHPUnit\Framework\TestCase;

/** What the match explainer reports for a field after a many field, for a long text and for the words of a phrase. */
final class MatchExplainerMutationTest extends TestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->tearDown();
        $this->connection->execute('CREATE TABLE me_doc (id bigint PRIMARY KEY, a text NOT NULL, b text NOT NULL)');
        $this->connection->execute('CREATE TABLE me_child (id serial PRIMARY KEY, doc_id bigint NOT NULL, label text)');
        $this->connection->execute('CREATE INDEX me_child_doc ON me_child (doc_id)');
        $this->connection->execute("INSERT INTO me_child (doc_id, label) VALUES (1, 'alpha')");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS me_doc, me_child, fuzzphony_me_docs, fuzzphony_me_docs__vocab, fuzzphony_me_docs__next, fuzzphony_me_docs__changes, fuzzphony_me_docs__values CASCADE');
    }

    private function index(): IndexDefinition
    {
        $index = IndexDefinition::builder('me_docs')->fromTable('me_doc')->field('a', 'A')
            ->field('label', 'B', many: ['from' => 'me_child', 'key' => 'doc_id', 'column' => 'label'])
            ->field('b', 'C')->sync('manual')->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex('me_docs');

        return $index;
    }

    /** @return list<array{string, string, string}> field, word, via of the words of document 1 */
    private function explain(IndexDefinition $index, Term|Phrase $node): array
    {
        $found = new MatchExplainer($this->connection, new Names())->explain($index, ['a', 'label', 'b'], $node, [1], new Thresholds(), false);

        return array_map(static fn(MatchedWord $m): array => [$m->field, $m->word, $m->via], $found['1'] ?? []);
    }

    public function testAFieldAfterAManyFieldIsExplainedToo(): void
    {
        $this->connection->execute("INSERT INTO me_doc VALUES (1, 'nothing', 'a zeta word')");

        self::assertSame([['b', 'zeta', 'exact']], $this->explain($this->index(), new Term('zeta')));
    }

    public function testAtMostFiftyWordsAreListedForOneDocument(): void
    {
        $words = array_map(static fn(int $i): string => sprintf('pre%03d', $i), range(1, 60));
        $this->connection->execute('INSERT INTO me_doc VALUES (1, :a, :b)', ['a' => implode(' ', $words), 'b' => 'x']);

        $found = $this->explain($this->index(), new Term('pre', true));

        self::assertCount(50, $found);
        self::assertSame(['a', 'pre001', 'prefix'], $found[0]);
        self::assertSame(['a', 'pre050', 'prefix'], $found[49]);
    }

    public function testTheWordsOfAPhraseAreNeverPrefixes(): void
    {
        $this->connection->execute("INSERT INTO me_doc VALUES (1, 'a cat sat', 'x')");

        self::assertSame([['a', 'sat', 'exact']], $this->explain($this->index(), new Phrase(['ca', 'sat'])));
    }
}
