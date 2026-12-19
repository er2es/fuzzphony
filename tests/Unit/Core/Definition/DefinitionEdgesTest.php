<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Definition;

use Fuzzphony\Core\Definition\ArrayDefinitionLoader;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\DefinitionValidator;
use Fuzzphony\Core\Definition\FieldDefinition;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexBuilder;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\IndexSource;
use Fuzzphony\Core\Definition\ManyValues;
use Fuzzphony\Core\Definition\Returnable;
use Fuzzphony\Core\Definition\Source;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\Weight;
use Fuzzphony\Core\Exception\InvalidArgument;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Sync\ReindexOptions;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Core\Database\Connection;
use PHPUnit\Framework\TestCase;

/** The edges of the definition layer: refusals that a malformed definition meets, each with its exact message. */
final class DefinitionEdgesTest extends TestCase
{
    private static function multi(): IndexDefinition
    {
        return IndexDefinition::builder('site')->sourceFromTable('item', 'item')->sourceFromTable('tag', 'tag')->field('title', 'A')->build();
    }

    public function testAMultiSourceIndexRefusesAYamlWatchOverride(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('"watch" cannot be set by a YAML override on index "site": its watches belong to its sources, declared where the index is defined.');
        new ArrayDefinitionLoader()->override(self::multi(), ['watch' => ['item' => 'SELECT :id']]);
    }

    public function testAnUnknownAnalyzerNamesTheOnesThereAre(): void
    {
        try {
            new ArrayDefinitionLoader()->load('items', ['source' => ['table' => 'item'], 'fields' => ['title' => ['weight' => 'A', 'analyzer' => 'nope']]]);
            self::fail('an unknown analyzer must be refused');
        } catch (InvalidDefinition $e) {
            self::assertStringContainsString('"analyzer" must be one of: ', $e->violations[0]);
            self::assertStringContainsString('got \'nope\'', $e->violations[0]);
        }
    }

    public function testAKeyLongerThanAnyKeyMayBeIsRefusedBeforeItIsValidated(): void
    {
        $key = CompositeKey::of(['a', 'b'], [IdType::String, IdType::Int]);
        $this->expectException(InvalidArgument::class);
        $this->expectExceptionMessage(sprintf('the key is longer than %d bytes', CompositeKey::MAX_BYTES));
        $key->parts(['a' => str_repeat('x', CompositeKey::MAX_BYTES + 1), 'b' => 1]);
    }

    public function testACjkFieldThatIsAlsoACodeOrManyFieldIsRefused(): void
    {
        $index = new IndexDefinition(
            name: 'cjk',
            source: Source::table('t'),
            fields: [
                new FieldDefinition('code', Weight::A, code: true, analyzer: \Fuzzphony\Core\Definition\Analyzer::Cjk),
                new FieldDefinition('tags', Weight::A, many: new ManyValues('tag', 'item_id', 'name'), analyzer: \Fuzzphony\Core\Definition\Analyzer::Cjk),
            ],
            sync: SyncMode::Manual,
            text: new \Fuzzphony\Core\Definition\TextConfig(language: 'simple'),
        );
        $violations = DefinitionValidator::validate($index);

        self::assertContains('Field "code": "analyzer: cjk" cannot be combined with "code".', $violations);
        self::assertContains('Field "tags": "analyzer: cjk" cannot be combined with "many".', $violations);
    }

    public function testAnAliasThatIsAlsoAPlainReturnableNameIsListedTwice(): void
    {
        $index = new IndexDefinition(name: 'items', source: Source::table('item'), fields: [new FieldDefinition('title', Weight::A)], sync: SyncMode::Manual, returnable: ['a'], returnableAs: ['a' => 'b']);

        self::assertContains('Returnable name "a" is listed twice.', DefinitionValidator::validate($index));
    }

    public function testAnIdPartListedTwiceIsNamed(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('part "a" is listed twice.');
        IndexDefinition::builder('x')->sourceFromTable('s', 't', idColumn: ['a', 'a'], idType: ['a' => 'int'])->field('t', 'A')->build();
    }

    public function testAMalformedWatchOfASourceIsReportedPerSource(): void
    {
        $builder = IndexDefinition::builder('x')
            ->sourceFromTable('s', 't', watch: [
                'a' => ['columns' => 'name'],
                'b' => ['key' => 5],
                7,
            ])
            ->sourceFromTable('r', 'u', returnable: ['x' => 'a'])
            ->field('t', 'A');
        try {
            $builder->build();
            self::fail('the malformed watches must be refused');
        } catch (InvalidDefinition $e) {
            self::assertContains('Source "s": watch on "a": "columns" must be a list of strings.', $e->violations);
            self::assertContains('Source "s": watch on "b": "key" must be a column name or a non-empty list of column names.', $e->violations);
            self::assertContains('Source "s": a watch is a Watch object or table => "SELECT ... :id" / table => { ids, key, columns }.', $e->violations);
        }
    }

    public function testAReturnableNameDeclaredWithTwoColumnsInOneSourceIsAClash(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('Source "s": Returnable name "b" is declared with two different columns ("b" and "c").');
        IndexDefinition::builder('x')->sourceFromTable('s', 't', returnable: ['b', 'b' => 'c'])->sourceFromTable('r', 'u')->field('t', 'A')->build();
    }

    public function testReturnableIgnoresEntriesThatAreNoColumnNames(): void
    {
        self::assertSame(['map' => ['a' => 'a'], 'clashes' => []], Returnable::normalise(['a', 5, 'x' => null]));
    }

    public function testAManyColumnListWithABlankEntryIsRefused(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('"many" needs "key"');
        ManyValues::fromArray('items', 'Field "city"', ['from' => 'address', 'key' => ['a', ''], 'column' => 'city']);
    }

    public function testAManyFieldThatIsReturnableIsOfferedByName(): void
    {
        $index = IndexDefinition::builder('customers')->fromTable('customer')->field('name', 'A')
            ->field('city', 'C', many: ['from' => 'address', 'key' => 'customer_id', 'column' => 'city'])
            ->returnable('city', 'name')
            ->build();

        self::assertSame(['city'], array_map(static fn(FieldDefinition $f): string => $f->name, $index->returnableManyFields()));
    }

    public function testWithSourcesReplacesTheSources(): void
    {
        $index = self::multi();
        $one = [new IndexSource('item', Source::table('item'))];

        self::assertSame($one, $index->withSources($one)->sources);
    }

    public function testASourceRebuildOfASingleSourceIndexIsRefusedByName(): void
    {
        $fuzzphony = new Fuzzphony(new PostgresEngine(self::createStub(Connection::class)), new IndexRegistry([IndexDefinition::builder('items')->fromTable('item')->field('title', 'A')->build()]));
        $this->expectException(InvalidArgument::class);
        $this->expectExceptionMessage('Index "items" has a single source, so there is no source "item" to rebuild alone (reindex the whole index).');
        $fuzzphony->reindex('items', new ReindexOptions(source: 'item'));
    }

    public function testASourceRebuildNamesTheSourcesOfAMultiSourceIndex(): void
    {
        $fuzzphony = new Fuzzphony(new PostgresEngine(self::createStub(Connection::class)), new IndexRegistry([self::multi()]));
        $this->expectException(InvalidArgument::class);
        $this->expectExceptionMessage('Index "site" has no source "nope". Its sources: item, tag.');
        $fuzzphony->reindex('site', new ReindexOptions(source: 'nope'));
    }
}
