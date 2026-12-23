<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\TestCase;

/** near(): every vocabulary word a mistyped word may stand for, with its number of edits, and nothing about how often it occurs. */
final class VocabularyNearTest extends TestCase
{
    private Connection $connection;
    private PostgresEngine $engine;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fz_near, fuzzphony_fz_near, fuzzphony_fz_near__vocab CASCADE');
        $this->connection->execute('CREATE TABLE fz_near (id bigint PRIMARY KEY, name text)');
        $this->connection->execute("INSERT INTO fz_near SELECT n, w FROM unnest(ARRAY['Walter Hughes', 'Hugo Roux', 'Hugo Meyer', 'Lucía Mouse', 'Larsson', 'Larsen', 'Szabó', 'Order hughe5']) WITH ORDINALITY AS t(w, n)");
        $this->engine = new PostgresEngine($this->connection);
        $fuzzphony = new Fuzzphony($this->engine, new IndexRegistry([self::index()]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex('fz_near');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_near, fuzzphony_fz_near, fuzzphony_fz_near__vocab CASCADE');
        $this->connection->execute("DELETE FROM fuzzphony_meta WHERE index_name = 'fz_near'");
    }

    public function testTheWordsWithinTheEditsAWordOfItsLengthMayHave(): void
    {
        self::assertSame([
            'huges' => ['hughes' => 1], // not hugo: two edits, and a word of five letters may have one; not hughe5: a code
            'larson' => ['larsen' => 1, 'larsson' => 1],
            'mosue' => ['mouse' => 1], // two letters swapped
            'SZABÓO' => ['szabo' => 1], // compared as the index writes words
            'lrssonn' => ['larsson' => 2],
        ], $this->engine->nearWords(self::index(), ['huges', 'larson', 'mosue', 'SZABÓO', 'lrssonn', 'xyzxyz']));
    }

    public function testWithoutAVocabularyThereIsNothingNear(): void
    {
        $this->connection->execute('DROP TABLE fuzzphony_fz_near__vocab');

        self::assertSame([], $this->engine->nearWords(self::index(), ['huges']));
        self::assertSame([], $this->engine->nearWords(self::index(), []));
    }

    private static function index(): IndexDefinition
    {
        return IndexDefinition::builder('fz_near')->fromTable('fz_near')->field('name', fuzzy: true)->build();
    }
}
