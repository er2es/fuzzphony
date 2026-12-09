<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Sync\ReindexOptions;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Sql\DocumentSql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An index identified by several columns: the sidecar, the refresh, the full reindex and the paging by tuple (sync "manual"). */
final class CompositeIdIndexTest extends TestCase
{
    private const string UUID_A = '0b1d2c3e-1111-4222-8333-444455556666';
    private const string UUID_B = 'ffffffff-0000-4000-8000-000000000001';

    private Connection $connection;
    private Fuzzphony $fuzzphony;

    #[\Override]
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

    #[\Override]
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

    /** @return iterable<string, array{mixed}> */
    public static function badKeys(): iterable
    {
        foreach (['nope', 'a|b|c', '', 'x|notanint', 'x|99999999999999999999', 'x|-', '%|2', 'acme|1x', 'acme|01', 'acme|+1', 'acme|-0', "ac\0me|1", "\xff|1", 'acme|1|'] as $i => $key) {
            yield 'text #' . $i => [$key];
        }
        yield 'missing part' => [['tenant' => 'acme']];
        yield 'NULL part' => [['tenant' => 'acme', 'line_no' => null]];
        yield 'unknown part' => [['tenant' => 'acme', 'line_no' => 1, 'extra' => 1]];
        yield 'misnamed part' => [['tenant' => 'acme', 'line' => 1]];
        yield 'list instead of names' => [['acme', 1]];
        yield 'float part' => [['tenant' => 'acme', 'line_no' => 1.5]];
        yield 'bool part' => [['tenant' => 'acme', 'line_no' => true]];
        yield 'nested array part' => [['tenant' => 'acme', 'line_no' => [1]]];
        yield 'string in an int part' => [['tenant' => 'acme', 'line_no' => '1x']];
        yield 'int past bigint' => [['tenant' => 'acme', 'line_no' => '9223372036854775808']];
        yield 'one scalar' => [7];
    }

    #[DataProvider('badKeys')]
    public function testABadKeyIsRefusedWithAMessageThatNeverEchoesItAndChangesNothing(mixed $key): void
    {
        try {
            /** @var list<int|string|array<array-key, mixed>> $ids */
            $ids = ['acme|1', $key];
            $this->fuzzphony->refresh('cmp_lines', $ids);
            self::fail('a bad key must be refused');
        } catch (InvalidArgument $e) {
            self::assertStringStartsWith('Composite key refused: ', $e->getMessage());
            foreach (['notanint', '99999999999999999999', '1x', 'a|b|c'] as $value) {
                self::assertStringNotContainsString($value, $e->getMessage());
            }
        }
        self::assertCount(10, $this->ids('cmp_lines', 'widget'), 'nothing was refreshed or removed');
    }

    public function testAnyCanonicalSpellingOfAKeyReachesTheSameRow(): void
    {
        $this->connection->execute("UPDATE fz_cmp_line SET label = 'tuned gadget' WHERE tenant = 'a|b' AND line_no = 1");
        $this->connection->execute("UPDATE fz_cmp_line SET label = 'tuned sprocket' WHERE tenant = '%7C' AND line_no = 3");

        self::assertSame(2, $this->fuzzphony->refresh('cmp_lines', [['tenant' => 'a|b', 'line_no' => 1], ['line_no' => '3', 'tenant' => '%7C']]), 'parts as an array, in any order, an int part as int or text');
        self::assertSame(['a%7Cb|1'], $this->ids('cmp_lines', 'gadget'));
        self::assertSame(['%257C|3'], $this->ids('cmp_lines', 'sprocket'));

        $this->connection->execute("UPDATE fz_cmp_line SET label = 'tuned gizmo' WHERE tenant = 'a|b' AND line_no = 1");
        self::assertSame(1, $this->fuzzphony->refresh('cmp_lines', ['a%7Cb|1', ['tenant' => 'a|b', 'line_no' => 1], 'a%7Cb|1']), 'the same key in three spellings is one document');
        self::assertSame(['a%7Cb|1'], $this->ids('cmp_lines', 'gizmo'));
        self::assertSame(1, $this->fuzzphony->refresh('cmp_lines', [['tenant' => 'é', 'line_no' => 4]]), 'NFC and NFD stay different keys');
        self::assertSame(1, $this->fuzzphony->refresh('cmp_lines', [['tenant' => '', 'line_no' => 6]]), 'an empty part is a value, not a NULL');
    }

    public function testUuidPartsAreCanonicalisedToLowerCase(): void
    {
        $this->connection->execute("UPDATE fz_cmp_note SET body = 'edited note' WHERE doc = :d AND seq = 2", ['d' => self::UUID_A]);

        self::assertSame(1, $this->fuzzphony->refresh('cmp_notes', [strtoupper(self::UUID_A) . '|2']));
        self::assertSame([self::UUID_A . '|2'], $this->ids('cmp_notes', 'edited'));
    }

    public function testAnArrayIdForASingleColumnIndexIsRefused(): void
    {
        $this->connection->execute('CREATE TABLE fz_cmp_null (id integer PRIMARY KEY, label text)');
        $single = IndexDefinition::builder('cmp_nulls')->fromTable('fz_cmp_null')->field('label', 'A')->sync('manual')->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$single]));
        $fuzzphony->schema()->apply($this->connection);

        $this->expectException(InvalidArgument::class);
        $fuzzphony->refresh('cmp_nulls', [['id' => 1]]);
    }

    public function testASearchHitCarriesTheKeyAndTheTypedParts(): void
    {
        $hit = $this->fuzzphony->in('cmp_lines')->query('pipe widget')->get()->hits[0];

        self::assertSame('a%7Cb|1', $hit->id);
        self::assertSame(['tenant' => 'a|b', 'line_no' => 1], $hit->idParts);
        self::assertSame(['tenant' => 'a|b', 'line_no' => 1], $hit->toArray()['idParts'] ?? null);
        self::assertSame($hit->idParts, $hit->withData([])->idParts, 'a copy keeps the parts');

        $note = $this->fuzzphony->in('cmp_notes')->query('second')->get()->hits[0];
        self::assertSame(['doc' => self::UUID_A, 'seq' => 2], $note->idParts);
    }

    public function testAHitsPartsAndKeyBothRefreshItsDocument(): void
    {
        $this->connection->execute("UPDATE fz_cmp_line SET label = 'roundtrip widget' WHERE tenant = '😀'");
        $hit = $this->fuzzphony->in('cmp_lines')->query('emoji')->get()->hits[0];

        self::assertSame(1, $this->fuzzphony->refresh('cmp_lines', [$hit->idParts ?? []]));
        self::assertSame(1, $this->fuzzphony->refresh('cmp_lines', [$hit->id]));
        self::assertSame([$hit->id], $this->ids('cmp_lines', 'roundtrip'));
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
