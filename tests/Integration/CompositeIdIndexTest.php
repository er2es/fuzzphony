<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\ReindexOptions;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use PHPUnit\Framework\TestCase;

/** An index identified by several columns: the sidecar, the refresh, the full reindex and the paging by tuple (sync "manual"). */
final class CompositeIdIndexTest extends TestCase
{
    private const string UUID_A = '0b1d2c3e-1111-4222-8333-444455556666';
    private const string UUID_B = 'ffffffff-0000-4000-8000-000000000001';

    private Connection $connection;
    private Fuzzphony $fuzzphony;

    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_cmp_line (tenant text NOT NULL, line_no integer NOT NULL, label text NOT NULL, PRIMARY KEY (tenant, line_no))');
        $this->connection->execute('CREATE TABLE fz_cmp_note (doc uuid NOT NULL, seq bigint NOT NULL, body text NOT NULL, PRIMARY KEY (doc, seq))');
        foreach (self::lines() as [$tenant, $no, $label]) {
            $this->connection->execute('INSERT INTO fz_cmp_line VALUES (:t, :n, :l)', ['t' => $tenant, 'n' => $no, 'l' => $label]);
        }
        $this->connection->execute("INSERT INTO fz_cmp_note VALUES (:d, 1, 'first uuid note'), (:d, 2, 'second uuid note'), (:e, 1, 'other uuid note')", ['d' => self::UUID_A, 'e' => self::UUID_B]);
        $indexes = [
            IndexDefinition::builder('cmp_lines')->fromTable('fz_cmp_line', ['tenant', 'line_no'])->idType(['tenant' => 'string', 'line_no' => 'int'])
                ->field('label', 'A', fuzzy: true)->language('english')->sync('manual')->build(),
            IndexDefinition::builder('cmp_notes')->fromTable('fz_cmp_note', ['doc', 'seq'])->idType(['doc' => 'uuid', 'seq' => 'int'])
                ->field('body', 'A')->language('english')->sync('manual')->build(),
        ];
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry($indexes));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('cmp_lines');
        $this->fuzzphony->reindex('cmp_notes');
    }

    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_cmp_line, fz_cmp_note, fz_cmp_null CASCADE');
        foreach (['cmp_lines', 'cmp_notes', 'cmp_nulls'] as $name) {
            $this->connection->execute(sprintf('DROP TABLE IF EXISTS fuzzphony_%1$s, fuzzphony_%1$s__next, fuzzphony_%1$s__changes, fuzzphony_%1$s__vocab CASCADE', $name));
        }
    }

    /** @return list<array{string, int, string}> adversarial tenants: the delimiter, the escape, escape-looking text, accents, an emoji */
    private static function lines(): array
    {
        return [
            ['acme', 1, 'plain widget'],
            ['a|b', 1, 'pipe widget'],
            ['%', 2, 'percent widget'],
            ['%7C', 3, 'escaped looking widget'],
            ['%25', 3, 'quoted five widget'],
            ['é', 4, 'accent widget'],
            ["e\u{301}", 4, 'decomposed widget'],
            ['😀', 5, 'emoji widget'],
            ['', 6, 'empty tenant widget'],
            ['|', 7, 'lone pipe widget'],
        ];
    }

    /** @return list<int|string> */
    private function ids(string $index, string $query, int $limit = 20): array
    {
        return $this->fuzzphony->in($index)->query($query)->limit($limit)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();
    }

    public function testTheSidecarHoldsTheCanonicalKeyOfEveryRow(): void
    {
        $expected = array_map(static fn(array $r): string => CompositeKey::encode([$r[0], (string) $r[1]]), self::lines());
        sort($expected, SORT_STRING);
        $stored = array_map(static fn(array $r): string => Coerce::str($r['id']), $this->connection->fetchAll('SELECT id FROM fuzzphony_cmp_lines ORDER BY id'));

        self::assertSame($expected, $stored, 'the key column is compared bytewise (collation C)');
    }

    public function testASearchReturnsTheEncodedKeyAndTellsTheLookalikesApart(): void
    {
        self::assertSame(['a%7Cb|1'], $this->ids('cmp_lines', 'pipe widget', 1));
        self::assertSame(['%25|2'], $this->ids('cmp_lines', 'percent'));
        self::assertSame(['%257C|3'], $this->ids('cmp_lines', 'escaped'));
        self::assertSame(['%2525|3'], $this->ids('cmp_lines', 'quoted'));
        self::assertSame(["e\u{301}|4"], $this->ids('cmp_lines', 'decomposed'));
        self::assertSame(['|6'], $this->ids('cmp_lines', 'empty'));
        self::assertSame(['%7C|7'], $this->ids('cmp_lines', 'lone'));
        self::assertCount(10, $this->ids('cmp_lines', 'widget'));
    }

    public function testUuidAndIntPartsAreCanonicalLowerCaseText(): void
    {
        self::assertEqualsCanonicalizing([self::UUID_A . '|1', self::UUID_A . '|2', self::UUID_B . '|1'], $this->ids('cmp_notes', 'uuid'));
        self::assertSame([self::UUID_A . '|2'], $this->ids('cmp_notes', 'second'));
    }

    public function testARefreshByKeyFollowsAnUpdateAndADelete(): void
    {
        $this->connection->execute("UPDATE fz_cmp_line SET label = 'renamed gadget' WHERE tenant = 'a|b' AND line_no = 1");
        $this->connection->execute("DELETE FROM fz_cmp_line WHERE tenant = '%' AND line_no = 2");
        self::assertSame(['a%7Cb|1'], $this->ids('cmp_lines', 'pipe widget', 1), 'not refreshed yet');

        self::assertSame(1, $this->fuzzphony->refresh('cmp_lines', ['a%7Cb|1']));
        self::assertSame(0, $this->fuzzphony->refresh('cmp_lines', ['%25|2']));

        self::assertSame(['%7C|7'], $this->ids('cmp_lines', 'pipe'));
        self::assertSame(['a%7Cb|1'], $this->ids('cmp_lines', 'gadget'));
        self::assertSame([], $this->ids('cmp_lines', 'percent'), 'the document of a deleted row is removed');
    }

    public function testARefreshOfOneKeyLeavesItsLookalikesAlone(): void
    {
        $this->connection->execute("UPDATE fz_cmp_line SET label = 'changed' WHERE line_no = 3");
        $this->fuzzphony->refresh('cmp_lines', ['%257C|3']);

        self::assertSame(['%257C|3'], $this->ids('cmp_lines', 'changed'));
        self::assertSame(['%2525|3'], $this->ids('cmp_lines', 'quoted'), 'the key with an escaped percent is another row');
    }

    public function testAForgedKeyMatchesNothingAndNeverFails(): void
    {
        $forged = ['nope', 'a|b|c', '', 'x|notanint', 'x|99999999999999999999', 'x|-', self::UUID_A . '|1', '%|2', 'acme|1x', 'acme|01', 'acme|1'];

        self::assertSame(1, $this->fuzzphony->refresh('cmp_lines', $forged), 'only the canonical key "acme|1" reaches a row');
        self::assertCount(10, $this->ids('cmp_lines', 'widget'));
        self::assertSame(['acme|1'], $this->ids('cmp_lines', 'plain'));
    }

    public function testTheRefreshReadsTheSourceThroughItsPrimaryKey(): void
    {
        $this->connection->execute("INSERT INTO fz_cmp_line SELECT 't' || g, g, 'bulk' FROM generate_series(1, 20000) AS g");
        $this->connection->execute('ANALYZE fz_cmp_line');
        $ids = "ARRAY['t5|5', 't6|6']";
        $plan = implode("\n", array_map(
            static fn(array $r): string => Coerce::str(array_values($r)[0]),
            $this->connection->fetchAll(sprintf('EXPLAIN SELECT * FROM (%s) AS doc WHERE doc.fz_id = ANY(%s)', DocumentSql::select($this->fuzzphony->definition('cmp_lines'), $ids), $ids)),
        ));

        self::assertStringNotContainsString('Seq Scan on fz_cmp_line', $plan);
    }

    public function testAFullReindexPagesByTupleAndPrunesWhatTheSourceLost(): void
    {
        $this->connection->execute("DELETE FROM fz_cmp_line WHERE tenant = '😀'");
        $this->connection->execute("INSERT INTO fz_cmp_line VALUES ('acme', 2, 'second widget'), ('zeta', 1, 'late widget')");
        $this->fuzzphony->reindex('cmp_lines', new ReindexOptions(batchSize: 3));

        self::assertCount(11, $this->ids('cmp_lines', 'widget'));
        self::assertSame([], $this->ids('cmp_lines', 'emoji'));
    }

    public function testSourceIdsPageThroughEveryRowOnce(): void
    {
        $engine = $this->fuzzphony->engine();
        $definition = $this->fuzzphony->definition('cmp_lines');
        $seen = [];
        $after = null;
        while (($page = $engine->sourceIds($definition, $after, 3)) !== []) {
            array_push($seen, ...$page);
            $after = $page[array_key_last($page)];
        }

        self::assertCount(10, $seen);
        self::assertCount(10, array_unique($seen));
    }

    public function testPruneOrphansRemovesTheDocumentOfARowThatIsGone(): void
    {
        $this->connection->execute("DELETE FROM fz_cmp_line WHERE tenant = '%7C'");

        self::assertSame(1, $this->fuzzphony->engine()->pruneOrphans($this->fuzzphony->definition('cmp_lines'), 4));
        self::assertCount(9, $this->ids('cmp_lines', 'widget'));
    }

    public function testARowWithANullPartIsNeverADocument(): void
    {
        $this->connection->execute('CREATE TABLE fz_cmp_null (a text, b integer, label text)');
        $this->connection->execute("INSERT INTO fz_cmp_null VALUES ('x', 1, 'complete row'), ('y', NULL, 'half row'), (NULL, 2, 'other half row')");
        $index = IndexDefinition::builder('cmp_nulls')->fromTable('fz_cmp_null', ['a', 'b'])->idType(['a' => 'string', 'b' => 'int'])->field('label', 'A')->language('english')->sync('manual')->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex('cmp_nulls');

        self::assertSame(['x|1'], $fuzzphony->in('cmp_nulls')->query('row')->get()->ids());
    }

    public function testTheHighlightReadsTheDocumentOfACompositeKey(): void
    {
        $hits = $this->fuzzphony->in('cmp_lines')->query('pipe widget')->highlight('label')->limit(1)->get();

        foreach ($hits as $hit) {
            self::assertSame('a%7Cb|1', $hit->id);
            self::assertSame('<mark>pipe</mark> <mark>widget</mark>', $hit->highlights['label']);
        }
        self::assertCount(1, $hits);
    }

    public function testTheSchemaCanBeAppliedAgain(): void
    {
        $this->fuzzphony->schema()->apply($this->connection);

        self::assertSame(['a%7Cb|1'], $this->ids('cmp_lines', 'pipe widget', 1));
    }
}
