<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Conformance\EngineConformanceTestCase;
use Fuzzphony\Tests\Fixtures\Indexes;
use PHPUnit\Framework\TestCase;

/** complete() asks the database whether the vocabulary is readable and for the normalised prefix in one statement, then for the words. */
final class VocabularyRoundTripsTest extends TestCase
{
    private InterceptingConnection $spy;
    private Fuzzphony $fuzzphony;

    #[\Override]
    protected function setUp(): void
    {
        $connection = PostgresTestCase::connect();
        PostgresTestCase::createFixtures($connection, EngineConformanceTestCase::fixtureRows());
        $index = Indexes::products('manual');
        $setup = new Fuzzphony(new PostgresEngine($connection), new IndexRegistry([$index]));
        $setup->schema()->apply($connection);
        $setup->reindex('products');
        $this->spy = new InterceptingConnection($connection);
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->spy), new IndexRegistry([$index]));
    }

    public function testACompletionTakesTwoStatementsAndKeepsItsAnswer(): void
    {
        $words = $this->fuzzphony->complete('products', 'MOU');
        self::assertContains('mouse', $words);
        self::assertCount(2, $this->spy->log, 'the readability check and the normalised prefix share one, the words are the other');

        $this->spy->reset();
        self::assertSame($words, $this->fuzzphony->complete('products', 'MOU'));
    }

    public function testAVocabularyThatIsNotThereSuggestsNothingInOneStatement(): void
    {
        PostgresTestCase::connect()->execute('DROP TABLE "fuzzphony_products__vocab"');

        self::assertSame([], $this->fuzzphony->complete('products', 'mou'));
        self::assertCount(1, $this->spy->log);
    }

    public function testAPrefixThatNormalisesToNothingAsksNoMore(): void
    {
        self::assertSame([], $this->fuzzphony->complete('products', '   '));
        self::assertLessThanOrEqual(1, count($this->spy->log));
    }
}
