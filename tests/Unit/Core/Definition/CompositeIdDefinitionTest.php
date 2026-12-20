<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Definition;

use Fuzzphony\Core\Definition\ArrayDefinitionLoader;
use Fuzzphony\Core\Definition\AttributeDefinitionLoader;
use Fuzzphony\Core\Definition\DefinitionValidator;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\ManyValues;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TriggerLevel;
use Fuzzphony\Core\Definition\Watch;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Engine\Postgres\Schema\Fingerprint;
use Fuzzphony\Engine\Postgres\Schema\Grant;
use Fuzzphony\Engine\Postgres\Schema\GrantRole;
use Fuzzphony\Engine\Postgres\Schema\Grants;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\Schema\SharedWatch;
use Fuzzphony\Tests\Fixtures\CompositeOrderLine;
use PHPUnit\Framework\TestCase;

/** The definition syntax of a composite id and of a composite watch key (spec 1.1.0, section 2). */
final class CompositeIdDefinitionTest extends TestCase
{
    public function testTheBuilderTakesAListOfIdColumnsAndATypePerPart(): void
    {
        $index = self::orderLines();

        self::assertSame(['order_id' => IdType::Int, 'line_no' => IdType::Int], $index->compositeKey()?->parts);
        self::assertSame('order_id', $index->source->idColumn, 'the first part, for display only');
        self::assertSame(['order_id', 'line_no'], $index->source->idColumns());
        self::assertSame(IdType::String, $index->idType, 'a composite id is stored as its text key');
        self::assertTrue($index->hasCompositeKey());
    }

    public function testOneTypeAppliesToEveryPart(): void
    {
        $index = IndexDefinition::builder('t')->fromTable('t', ['a', 'b'])->idType('uuid')->field('name', 'A')->build();

        self::assertSame(['a' => IdType::Uuid, 'b' => IdType::Uuid], $index->compositeKey()?->parts);
        $default = IndexDefinition::builder('t')->fromTable('t', ['a', 'b'])->field('name', 'A')->build();
        self::assertSame(['a' => IdType::Int, 'b' => IdType::Int], $default->compositeKey()?->parts);
    }

    public function testTheSelfWatchOfATableSourceIsKeyedByEveryPart(): void
    {
        $watch = self::orderLines()->effectiveWatches()[0];

        self::assertEquals(new Watch('order_line', 'SELECT :order_id, :line_no', 'order_id', keyColumns: ['order_id', 'line_no']), $watch);
    }

    public function testAListOfOneIsTheSingleColumnForm(): void
    {
        $listed = IndexDefinition::builder('t')->fromTable('t', ['code'])->idType(['code' => 'string'])->field('name', 'A')->watch('x', 'SELECT :id', ['id'])->build();
        $plain = IndexDefinition::builder('t')->fromTable('t', 'code')->idType('string')->field('name', 'A')->watch('x', 'SELECT :id', 'id')->build();

        self::assertEquals($plain, $listed);
        self::assertNull($listed->compositeKey());
        self::assertSame(Fingerprint::definition($plain), Fingerprint::definition($listed));
    }

    public function testAnExpressionIdIsAColumnAliasOfAQuerySourceWithACompositeWatchKey(): void
    {
        $index = IndexDefinition::builder('orders')
            ->fromQuery('SELECT o.tenant_id, o.order_no, o.note FROM orders o', ['tenant_id', 'order_no'])->idType(['tenant_id' => 'int', 'order_no' => 'string'])
            ->field('note', 'B')
            ->watch('orders', 'SELECT :tenant_id, :order_no', ['tenant_id', 'order_no'])
            ->watch('order_line', 'SELECT :tenant_id, :order_no', ['tenant_id', 'order_no', 'line_no'], columns: ['description'])
            ->watch('order_note', 'SELECT tenant_id, order_no FROM order_note WHERE id = :id')
            ->build();

        self::assertSame(['tenant_id' => IdType::Int, 'order_no' => IdType::String], $index->compositeKey()?->parts);
        self::assertSame(['tenant_id', 'order_no', 'line_no'], $index->watches[1]->keyColumns);
        self::assertSame('tenant_id', $index->watches[1]->keyColumn);
        self::assertSame([], $index->watches[2]->keyColumns, 'a single-key watch may return a composite id');
    }

    public function testYamlTakesTheListAndMapForms(): void
    {
        $loader = new ArrayDefinitionLoader();
        $yaml = $loader->load('order_lines', [
            'source' => ['table' => 'order_line', 'id' => ['order_id', 'line_no']],
            'id_type' => ['order_id' => 'int', 'line_no' => 'int'],
            'fields' => ['description' => ['weight' => 'A', 'fuzzy' => true]],
            'filters' => ['order_id' => 'int'],
            'watch' => ['order_note' => ['ids' => 'SELECT :order_id, :line_no', 'key' => ['order_id', 'line_no']]],
        ]);

        self::assertEquals(self::orderLines()->withWatches([new Watch('order_note', 'SELECT :order_id, :line_no', 'order_id', keyColumns: ['order_id', 'line_no'])]), $yaml);
        $scalar = $loader->load('t', ['source' => ['query' => 'SELECT a, b, name FROM t', 'id' => ['a', 'b']], 'id_type' => 'string', 'fields' => ['name' => 'A'], 'watch' => ['t' => ['ids' => 'SELECT :a, :b', 'key' => ['a', 'b']]]]);
        self::assertSame(['a' => IdType::String, 'b' => IdType::String], $scalar->compositeKey()?->parts);
    }

    public function testACompositeSourceOfAMultiSourceIndex(): void
    {
        $index = new ArrayDefinitionLoader()->load('site', [
            'sources' => [
                'line' => ['table' => 'order_line', 'id' => ['order_id', 'line_no'], 'id_type' => ['order_id' => 'int', 'line_no' => 'int'], 'watch' => ['order_note' => ['ids' => 'SELECT :order_id, :line_no', 'key' => ['order_id', 'line_no']]]],
                'order' => ['table' => 'orders'],
            ],
            'fields' => ['title' => 'A'],
        ]);

        $line = $index->sourceNamed('line') ?? self::fail('no source line');
        self::assertSame(['order_id' => IdType::Int, 'line_no' => IdType::Int], $line->source->key?->parts);
        self::assertSame(IdType::String, $line->idType);
        self::assertNull(($index->sourceNamed('order') ?? self::fail('no source order'))->source->key);
        self::assertNull($index->compositeKey(), 'each source has its own key');
        self::assertTrue($index->hasCompositeKey());
        $watches = $line->effectiveWatches();
        self::assertEquals(new Watch('order_line', 'SELECT :order_id, :line_no', 'order_id', null, 'line', ['order_id', 'line_no']), $watches[0]);
        self::assertSame(['order_id', 'line_no'], $watches[1]->keyColumns);
        self::assertSame('line', $watches[1]->source);
    }

    public function testTheAttributeNamesTheIdColumnsWithTheirTypes(): void
    {
        $index = new AttributeDefinitionLoader()->load(CompositeOrderLine::class);

        self::assertSame(['order_id' => IdType::Int, 'line_no' => IdType::Int], $index->compositeKey()?->parts);
        self::assertSame('order_line', $index->source->table);
    }

    /** @return array<string, array{\Closure(): mixed, string}> */
    public static function refused(): array
    {
        $base = static fn() => IndexDefinition::builder('t')->field('name', 'A');

        return [
            'empty id list' => [static fn() => $base()->fromTable('t', []), 'The id must be a column name or a non-empty list of column names'],
            'non-string id part' => [static fn() => self::call($base(), 'fromTable', 't', ['a', 1]), 'The id must be a column name or a non-empty list'],
            'map as id' => [static fn() => self::call($base(), 'fromTable', 't', ['a' => 'x', 'b' => 'y']), 'The id must be a column name or a non-empty list'],
            'invalid part' => [static fn() => $base()->fromTable('t', ['a', 'b-c'])->build(), 'Id part "b-c" is not a valid column name.'],
            'duplicate part' => [static fn() => $base()->fromTable('t', ['a', 'a'])->build(), 'Id part "a" is listed twice.'],
            'too many parts' => [static fn() => $base()->fromTable('t', ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i'])->build(), 'Id has 9 parts: a composite key has at most 8.'],
            'date part' => [static fn() => $base()->fromTable('t', ['day', 'seq'])->idType(['day' => 'date', 'seq' => 'int']), 'Unknown id type "date" of id part "day". Allowed: int, uuid, string.'],
            'unknown typed part' => [static fn() => $base()->fromTable('t', ['a', 'b'])->idType(['a' => 'int', 'b' => 'int', 'c' => 'int'])->build(), 'The id type names "c", which is not a part of the id (a, b).'],
            'untyped part' => [static fn() => $base()->fromTable('t', ['a', 'b'])->idType(['a' => 'int'])->build(), 'The id type gives no type for the id part "b"'],
            'type list' => [static fn() => self::call($base(), 'idType', ['int', 'int']), 'must be one type (int, uuid, string) or a map of id part => type'],
            ':id on a composite key' => [static fn() => $base()->fromTable('t', ['a', 'b'])->watch('x', 'SELECT :id', ['a', 'b'])->build(), 'Watch on "x": ":id" is not a column of its key (a, b)'],
            'no placeholder' => [static fn() => $base()->watch('x', 'SELECT 1', ['a', 'b'])->build(), 'Watch on "x": affectedIds must be a SELECT that binds the key columns of the changed row by name, e.g. "SELECT :a, :b".'],
            'not a select' => [static fn() => $base()->watch('x', 'DELETE FROM t WHERE a = :a', ['a', 'b'])->build(), 'affectedIds must be a SELECT'],
            'duplicate watch key part' => [static fn() => $base()->watch('x', 'SELECT :a', ['a', 'a'])->build(), 'Watch on "x": key part "a" is listed twice.'],
            'bad watch key part' => [static fn() => $base()->watch('x', 'SELECT :a', ['a', 'b c'])->build(), 'Watch on "x": key part "b c" is not a valid column name.'],
            'empty watch key' => [static fn() => $base()->watch('x', 'SELECT :a', []), 'The key of the watch on "x" must be a column name or a non-empty list'],
            'many on a composite id' => [static fn() => $base()->fromTable('t', ['a', 'b'])->field('city', 'C', many: ['from' => 'address', 'key' => 'a', 'column' => 'city'])->build(), 'Field "city": many "key" pairs with the parts of the id by position, so it must name 2 columns of "address" (one per id part: a, b).'],
            'many key list on a single id' => [static fn() => $base()->field('city', 'C', many: ['from' => 'address', 'key' => ['a', 'b'], 'column' => 'city'])->build(), 'Field "city": many "key" names 2 columns, but the id of the index is one column'],
            'many key of three on two parts' => [static fn() => $base()->fromTable('t', ['a', 'b'])->filter('city', 'string', many: ['from' => 'address', 'key' => ['a', 'b', 'c'], 'column' => 'city'])->build(), 'Filter "city": many "key" pairs with the parts of the id by position, so it must name 2 columns'],
            'many key part twice' => [static fn() => $base()->fromTable('t', ['a', 'b'])->field('city', 'C', many: ['from' => 'address', 'key' => ['a', 'a'], 'column' => 'city'])->build(), 'Field "city": many "key" lists a column twice (a, a).'],
            'many id not a list of names' => [static fn() => $base()->field('city', 'C', many: ['from' => 'address', 'key' => 'a', 'column' => 'city', 'id' => ['x' => 'y']]), 'many "id" must be the child table\'s primary key column'],
            'id type on a multi-source index' => [static fn() => $base()->idType(['a' => 'int'])->source('s', 'SELECT id, name FROM s')->build(), 'declares the id type inside each source'],
        ];
    }

    /** @param \Closure(): mixed $build */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testABadCompositeDefinitionIsRefusedWithAMessageNamingTheField(\Closure $build, string $message): void
    {
        try {
            $build();
            self::fail('accepted');
        } catch (InvalidDefinition $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testACastInTheWatchSelectIsNoPlaceholder(): void
    {
        $index = IndexDefinition::builder('t')->fromTable('t', ['a', 'b'])->field('name', 'A')->watch('x', 'SELECT :a::bigint, CAST(:b AS text)', ['a', 'b'])->build();

        self::assertSame(['a', 'b'], $index->watches[0]->keyColumns);
    }

    public function testAColonInAStringLiteralIsNoPlaceholderAndPlaceholdersAreCaseSensitive(): void
    {
        $watch = IndexDefinition::builder('t')->fromTable('t', ['a', 'b'])->field('name', 'A')
            ->watch('x', "SELECT :a, :b FROM t WHERE note <> 'x:a it''s :b' AND \"col:a\" IS NOT NULL", ['a', 'b'])->build()->watches[0];

        self::assertSame("SELECT k.\"a\", k.\"b\" FROM t WHERE note <> 'x:a it''s :b' AND \"col:a\" IS NOT NULL", \Fuzzphony\Engine\Postgres\Schema\WatchSql::affected($watch, 'k'));
        $this->expectExceptionMessage('":A" is not a column of its key (a, b)');
        IndexDefinition::builder('t')->fromTable('t', ['a', 'b'])->field('name', 'A')->watch('x', 'SELECT :A, :b', ['a', 'b'])->build();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function badYaml(): array
    {
        return [
            'id map' => [['source' => ['table' => 't', 'id' => ['a' => 'x']], 'fields' => ['n' => 'A']], '"source.id" must be a column name or a list of column names'],
            'id number' => [['source' => ['table' => 't', 'id' => 5], 'fields' => ['n' => 'A']], '"source.id" must be a column name or a list'],
            'id_type list' => [['source' => ['table' => 't', 'id' => ['a', 'b']], 'id_type' => ['int', 'int'], 'fields' => ['n' => 'A']], '"id_type" must be a type (int, uuid, string) or a map of id part => type'],
            'watch key map' => [['fields' => ['n' => 'A'], 'watch' => ['x' => ['ids' => 'SELECT :a', 'key' => ['a' => 1]]]], 'Watch "x" "key" must be a column name or a list of column names'],
            'source id_type list' => [['sources' => ['s' => ['table' => 's', 'id' => ['a', 'b'], 'id_type' => ['int']]], 'fields' => ['n' => 'A']], 'Source "s": "id_type" must be a type'],
            'source id map' => [['sources' => ['s' => ['table' => 's', 'id' => ['a' => 'b']]], 'fields' => ['n' => 'A']], 'Source "s": "id" must be a column name or a list'],
        ];
    }

    /** @param array<string, mixed> $config */
    #[\PHPUnit\Framework\Attributes\DataProvider('badYaml')]
    public function testABadYamlShapeIsRefused(array $config, string $message): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage($message);

        new ArrayDefinitionLoader()->load('t', $config);
    }

    public function testTheFingerprintsOfASingleIdIndexAreUnchangedAndACompositeKeyChangesThem(): void
    {
        $plain = IndexDefinition::builder('t')->fromTable('t', 'a')->field('name', 'A')->build();
        $composite = IndexDefinition::builder('t')->fromTable('t', ['a', 'b'])->field('name', 'A')->build();
        $retyped = IndexDefinition::builder('t')->fromTable('t', ['a', 'b'])->idType(['a' => 'int', 'b' => 'string'])->field('name', 'A')->build();

        self::assertNotSame(Fingerprint::definition($plain), Fingerprint::definition($composite));
        self::assertNotSame(Fingerprint::documents($plain), Fingerprint::documents($composite));
        self::assertNotSame(Fingerprint::definition($composite), Fingerprint::definition($retyped));
        self::assertNotSame(Fingerprint::documents($composite), Fingerprint::documents($retyped));
        $keyed = $plain->withWatches([new Watch('x', 'SELECT :a', 'a', keyColumns: ['a', 'b'])]);
        self::assertNotSame(Fingerprint::definition($plain->withWatches([new Watch('x', 'SELECT :a', 'a')])), Fingerprint::definition($keyed));
    }

    public function testManyValuesPairTheirKeyWithTheIdPartsAndKeepEveryListInTheirExports(): void
    {
        $yaml = new ArrayDefinitionLoader()->load('orders', [
            'source' => ['table' => 'orders', 'id' => ['tenant_id', 'order_no']],
            'id_type' => ['tenant_id' => 'int', 'order_no' => 'string'],
            'fields' => ['title' => 'A', 'lines' => ['many' => ['from' => 'order_line', 'key' => ['tenant_id', 'order_no'], 'column' => 'description', 'id' => ['tenant_id', 'order_no', 'line_no']]]],
        ]);
        $many = $yaml->field('lines')?->many;

        self::assertNotNull($many);
        self::assertSame(['tenant_id', 'order_no'], $many->keyColumns());
        self::assertSame(['tenant_id', 'order_no', 'line_no'], $many->idColumns());
        self::assertSame(['from' => 'order_line', 'key' => ['tenant_id', 'order_no'], 'column' => 'description', 'id' => ['tenant_id', 'order_no', 'line_no']], $many->toArray());
        self::assertSame(['order_line', 'key:tenant_id, order_no', 'description', 50, 'id:tenant_id, order_no, line_no'], $many->documentsFingerprint());
        self::assertSame(['order_line', 'customer_id', 'city', 50, 'id'], new ManyValues('order_line', 'customer_id', 'city')->documentsFingerprint(), 'a single column keeps its hash');
        $watch = $yaml->manyWatches()[0];
        self::assertSame(['order_line', 'SELECT :tenant_id, :order_no', ['tenant_id', 'order_no']], [$watch->table, $watch->affectedIds, $watch->keyColumns]);
        $sql = new PostgresSchemaGenerator()->index($yaml)->toSql();
        self::assertStringContainsString('c."tenant_id" = d."tenant_id" AND c."order_no" = d."order_no"', $sql);
        self::assertStringContainsString('ROW(c."tenant_id", c."order_no", c."line_no") AS pk', $sql);
        self::assertStringContainsString('doc text COLLATE "C" NOT NULL', $sql);
    }

    public function testACompositeDefinitionSurvivesSerialization(): void
    {
        $index = self::orderLines();

        self::assertEquals($index, unserialize(serialize($index)));
    }

    public function testAMultiSourceIndexStoresACompositeSourceAsItsKindAndCanonicalKey(): void
    {
        $site = IndexDefinition::builder('site')
            ->sourceFromTable('line', 'order_line', idType: ['order_id' => 'int', 'line_no' => 'int'], idColumn: ['order_id', 'line_no'])
            ->sourceFromTable('order', 'orders')
            ->field('name', 'A')->build();
        $sql = new PostgresSchemaGenerator()->index($site)->toSql();

        self::assertStringContainsString("'line:' || ((d.\"order_id\")::bigint::text || '|' || (d.\"line_no\")::bigint::text)::text AS fz_id", $sql);
        self::assertStringContainsString('"id" text COLLATE "C"', $sql);
        self::assertSame(['line', '10|2'], $site->parseKey('line:10|2'));
        self::assertSame(['order', 7], $site->parseKey('order:7'));
        self::assertSame(['order_id' => 10, 'line_no' => 2], $site->idParts('line:10|2'));
        self::assertNull($site->idParts('order:7'));
        self::assertNull($site->idParts('nope:7'));
    }

    public function testACompositeKeyedIndexKeepsItsOwnStatementTriggersInsteadOfTheSharedOne(): void
    {
        $composite = self::orderLines()->withSync(SyncMode::Queue)->withTriggerLevel(TriggerLevel::Statement);
        $keyedWatch = IndexDefinition::builder('t')->fromTable('t')->field('name', 'A')->watch('t')->watch('x', 'SELECT id FROM t WHERE a = :a AND b = :b', ['a', 'b'])->build();

        self::assertFalse(SharedWatch::applies($composite));
        self::assertFalse(SharedWatch::applies($keyedWatch));
        self::assertTrue(SharedWatch::applies($keyedWatch->withWatches([new Watch('t')])));
        $sql = new PostgresSchemaGenerator()->index($composite)->toSql();
        self::assertStringContainsString('Remove the function that drains the shared change log (this sync mode does not use it)', $sql);
        self::assertStringContainsString('REFERENCING NEW TABLE AS fz_new', $sql);
        self::assertStringContainsString(
            "SELECT DISTINCT 'order_lines', ((a.fz_p1)::bigint::text || '|' || (a.fz_p2)::bigint::text) FROM fz_new AS r LEFT JOIN fz_old o ON (o.\"order_id\", o.\"line_no\") = (r.\"order_id\", r.\"line_no\") CROSS JOIN LATERAL (SELECT r.\"order_id\", r.\"line_no\") AS a(fz_p1, fz_p2) WHERE a.fz_p1 IS NOT NULL AND a.fz_p2 IS NOT NULL AND (o.\"order_id\" IS NULL OR (",
            $sql,
        );
        $grants = array_map(static fn(Grant $g): string => implode(',', $g->privileges) . ' ' . $g->object, new Grants(new Names(), false)->for(GrantRole::Search, [$composite]));
        self::assertContains('INSERT,UPDATE "public"."fuzzphony_queue"', $grants, 'a writer queues the changed rows itself');
        self::assertNotContains('INSERT "public"."fuzzphony_watch_log"', $grants);
        $row = new PostgresSchemaGenerator()->index($composite->withSync(SyncMode::Trigger)->withTriggerLevel(TriggerLevel::Row))->toSql();
        self::assertStringContainsString('OR NEW."order_id" IS DISTINCT FROM OLD."order_id" OR NEW."line_no" IS DISTINCT FROM OLD."line_no") THEN', $row, 'a changed key part refreshes the old and the new document');
        self::assertStringContainsString('FROM (SELECT OLD."order_id", OLD."line_no") AS a(fz_p1, fz_p2) WHERE a.fz_p1 IS NOT NULL AND a.fz_p2 IS NOT NULL', $row);
    }

    public function testAWatchThatSelectsOnlyPlaceholdersMustReturnOneColumnPerIdPart(): void
    {
        $violations = DefinitionValidator::validate(self::orderLines()->withWatches([new Watch('order_line')]));

        self::assertContains('Watch on "order_line": "SELECT :id" returns 1 column(s) but a document id has 2 (order_id, line_no): select one column per id part, in the order of the id.', $violations);
    }

    /** A call with an argument of the wrong shape (what a hand-written array or YAML can pass), out of the static types' sight. */
    private static function call(object $object, string $method, mixed ...$arguments): mixed
    {
        return new \ReflectionMethod($object, $method)->invoke($object, ...$arguments);
    }

    private static function orderLines(): IndexDefinition
    {
        return IndexDefinition::builder('order_lines')
            ->fromTable('order_line', ['order_id', 'line_no'])
            ->idType(['order_id' => 'int', 'line_no' => 'int'])
            ->field('description', 'A', fuzzy: true)
            ->filter('order_id', 'int')
            ->build();
    }
}
