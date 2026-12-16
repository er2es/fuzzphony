<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use PHPUnit\Framework\TestCase;

/**
 * A source that is a GROUP BY query is not flattened by the planner, so the orphan check of a refresh and of a prune has to carry the
 * restriction to the batch inside the anti-join (the join qual is not pushed into it): the result must stay the same.
 */
final class GroupedSourceOrphanTest extends TestCase
{
    private Connection $connection;
    private Fuzzphony $fuzzphony;
    private IndexDefinition $index;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fz_gs_parent, fz_gs_tag, fuzzphony_gs_docs, fuzzphony_gs_docs__vocab, fuzzphony_gs_docs__next, fuzzphony_gs_docs__changes CASCADE');
        $this->connection->execute('CREATE TABLE fz_gs_parent (id bigint PRIMARY KEY, name text NOT NULL)');
        $this->connection->execute('CREATE TABLE fz_gs_tag (id serial PRIMARY KEY, parent bigint NOT NULL, tag text NOT NULL)');
        for ($i = 1; $i <= 5; ++$i) {
            $this->connection->execute('INSERT INTO fz_gs_parent VALUES (:i, :n)', ['i' => $i, 'n' => 'Parent' . $i]);
            $this->connection->execute('INSERT INTO fz_gs_tag (parent, tag) VALUES (:i, :a), (:i, :b)', ['i' => $i, 'a' => 'alpha', 'b' => 'beta']);
        }
        $this->index = IndexDefinition::builder('gs_docs')
            ->fromQuery('SELECT p.id, p.name || \' \' || string_agg(t.tag, \' \') AS body FROM fz_gs_parent p JOIN fz_gs_tag t ON t.parent = p.id GROUP BY p.id, p.name')
            ->field('body', 'A')
            ->sync('manual')
            ->build();
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$this->index]));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('gs_docs');
    }

    private function docs(): int
    {
        return Coerce::int($this->connection->fetchValue('SELECT count(*) FROM fuzzphony_gs_docs'));
    }

    public function testTheRefreshFunctionRestrictsTheGroupedSourceToTheBatchInsideTheOrphanCheck(): void
    {
        $body = Coerce::str($this->connection->fetchValue("SELECT prosrc FROM pg_proc WHERE proname LIKE 'fuzzphony%refresh%gs_docs%' AND proname NOT LIKE '%next%' LIMIT 1"));
        self::assertStringContainsString('WHERE doc.fz_id = ANY(p_ids) AND doc.fz_id = s.id', $body);
    }

    public function testARefreshStillDeletesADocumentTheSourceNoLongerReturnsAndKeepsTheOthers(): void
    {
        self::assertSame(5, $this->docs());
        $this->connection->execute('DELETE FROM fz_gs_tag WHERE parent = 3');
        $this->connection->execute('UPDATE fz_gs_parent SET name = :n WHERE id = 2', ['n' => 'Renamed']);
        $this->fuzzphony->engine()->refresh($this->index, [2, 3, 4]);

        self::assertSame(4, $this->docs(), 'parent 3 has no tag row left: the grouped source returns no document for it');
        self::assertSame(0, Coerce::int($this->connection->fetchValue('SELECT count(*) FROM fuzzphony_gs_docs WHERE id = 3')));
        self::assertSame(1, Coerce::int($this->connection->fetchValue('SELECT count(*) FROM fuzzphony_gs_docs WHERE id = 4')));
    }

    public function testPruneRemovesTheOrphansOfAGroupedSourceInEveryBatch(): void
    {
        $this->connection->execute('DELETE FROM fz_gs_tag WHERE parent IN (1, 3, 5)');
        $removed = $this->fuzzphony->engine()->pruneOrphans($this->index, 2);

        self::assertSame(3, $removed);
        self::assertSame(2, $this->docs());
    }
}
