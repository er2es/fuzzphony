<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Definition;

use Fuzzphony\Core\Definition\Analyzer;
use Fuzzphony\Core\Definition\CompositeKey;
use Fuzzphony\Core\Definition\DefinitionValidator;
use Fuzzphony\Core\Definition\FieldDefinition;
use Fuzzphony\Core\Definition\FilterDefinition;
use Fuzzphony\Core\Definition\FilterType;
use Fuzzphony\Core\Definition\IdType;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Definition\IndexSource;
use Fuzzphony\Core\Definition\ManyValues;
use Fuzzphony\Core\Definition\Source;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Definition\TextConfig;
use Fuzzphony\Core\Definition\Watch;
use Fuzzphony\Core\Definition\Weight;
use PHPUnit\Framework\TestCase;

/** The exact problems DefinitionValidator reports for a source, its watches and its returnable columns, with the source's name in front in a multi-source index. */
final class DefinitionValidatorSourceMutationTest extends TestCase
{
    private const string TAG_QUERY = 'Source query must not contain "$fuzzphony$": it is embedded in generated function bodies quoted with that tag. Use another dollar-quote tag or a plain string literal.';

    /**
     * @param list<IndexSource> $sources
     *
     * @return list<string>
     */
    private static function multi(array $sources): array
    {
        return DefinitionValidator::validate(new IndexDefinition(
            name: 'mixed',
            source: $sources[0]->source,
            fields: [new FieldDefinition('name', Weight::A)],
            idType: IdType::String,
            sync: SyncMode::Manual,
            sources: $sources,
        ));
    }

    /**
     * @param list<Watch>           $watches
     * @param list<string>          $returnable
     * @param array<string, string> $returnableAs
     *
     * @return list<string>
     */
    private static function single(Source $source, array $watches = [], array $returnable = [], array $returnableAs = []): array
    {
        return DefinitionValidator::validate(new IndexDefinition(
            name: 'things',
            source: $source,
            fields: [new FieldDefinition('name', Weight::A)],
            watches: $watches,
            sync: SyncMode::Manual,
            returnable: $returnable,
            returnableAs: $returnableAs,
        ));
    }

    public function testEveryProblemOfASourceStartsWithTheNameOfTheSource(): void
    {
        $violations = self::multi([
            new IndexSource('person', Source::query('DELETE FROM person', 'bad id'), [
                new Watch('bad table', 'x', 'bad key', ['bad col']),
                new Watch('person', 'SELECT :id /* $fuzzphony$ */'),
            ]),
            new IndexSource('company', Source::query('SELECT $fuzzphony$ FROM company')),
        ]);

        self::assertSame([
            'Source "person": Source query must be a SELECT (or WITH ... SELECT) statement.',
            'Source "person": Id column "bad id" is not a valid column name.',
            'Source "person": Watched table "bad table" is not a valid identifier.',
            'Source "person": Watch key column "bad key" is not a valid column name.',
            'Source "person": Watch on "bad table": affectedIds must be a SELECT containing ":id" exactly once, e.g. "SELECT id FROM product WHERE brand_id = :id".',
            'Source "person": Watch on "bad table": column "bad col" is not a valid column name.',
            'Source "person": Watch on "person": affectedIds must not contain "$fuzzphony$": it is embedded in generated trigger functions quoted with that tag. Use another dollar-quote tag or a plain string literal.',
            'Source "company": ' . self::TAG_QUERY,
        ], $violations);
    }

    public function testAWatchThatReturnsTheWrongNumberOfColumnsQuotesItsTrimmedSql(): void
    {
        $source = Source::table('order_line')->withKey(CompositeKey::of(['order_id', 'line_no'], IdType::Int));

        $violations = self::single($source, [new Watch('order_line', "  SELECT :order_id  \n", 'order_id')]);

        self::assertSame([
            'Watch on "order_line": affectedIds must be a SELECT containing ":id" exactly once, e.g. "SELECT id FROM product WHERE brand_id = :id".',
            'Watch on "order_line": "SELECT :order_id" returns 1 column(s) but a document id has 2 (order_id, line_no): select one column per id part, in the order of the id.',
        ], $violations);
    }

    public function testEveryProblemOfACompositeWatchKeyIsKept(): void
    {
        $source = Source::table('order_line')->withKey(CompositeKey::of(['order_id', 'line_no'], IdType::Int));

        $violations = self::single($source, [new Watch('order_line', 'SELECT :order_id, :line_no', 'order_id', null, null, ['order_id', 'order_id', 'bad col'])]);

        self::assertSame([
            'Watch on "order_line": key part "bad col" is not a valid column name.',
            'Watch on "order_line": key part "order_id" is listed twice.',
        ], array_values(array_filter($violations, static fn(string $v): bool => str_contains($v, 'key part'))));
        self::assertGreaterThan(1, count(array_filter($violations, static fn(string $v): bool => str_starts_with($v, 'Watch on "order_line": key part'))), 'one call reports all of them, not the first');
    }

    public function testTheProblemsOfTheReturnableColumnsAreNamedWithTheSourceLabel(): void
    {
        $violations = self::multi([new IndexSource('person', Source::table('person'), returnable: ['ok', 'ok', 'bad col'], returnableAs: ['bad al' => 'c', 'al' => 'bad c', 'ok' => 'd'])]);

        self::assertSame([
            'Source "person": Returnable alias "bad al" is not a valid column name.',
            'Source "person": Returnable column "bad c" (alias "al") is not a valid column name.',
            'Source "person": Returnable name "ok" is listed twice.',
            'Source "person": Returnable column "ok" is listed twice.',
            'Source "person": Returnable column "bad col" is not a valid column name.',
        ], $violations);
    }

    public function testTheReturnableCountAddsTheAliasesToTheColumns(): void
    {
        $columns = array_map(static fn(int $i): string => 'c' . $i, range(1, 30));
        $aliases = [];
        foreach (range(1, 25) as $i) {
            $aliases['a' . $i] = 'x' . $i;
        }

        self::assertSame(['At most 50 returnable columns are allowed, got 55.'], self::single(Source::table('t'), [], $columns, $aliases));
    }

    public function testCjkNeedsTheSimpleLanguageAndSaysWhichOneTheIndexHas(): void
    {
        $index = new IndexDefinition(name: 'zh', source: Source::table('zh'), fields: [new FieldDefinition('name', Weight::A, analyzer: Analyzer::Cjk)], text: new TextConfig('english'), sync: SyncMode::Manual);

        self::assertSame(['Field "name": analyzer "cjk" needs the text language "simple" (bigram tokens must not be stemmed or stop-worded), the index has "english".'], DefinitionValidator::validate($index));
    }

    public function testAManyFieldAfterAPlainOneIsStillChecked(): void
    {
        $index = new IndexDefinition(
            name: 'customers',
            source: Source::table('customer'),
            fields: [new FieldDefinition('name', Weight::A), new FieldDefinition('city', Weight::B, column: 'town', many: new ManyValues('address', 'customer_id', 'city'))],
            sync: SyncMode::Manual,
        );

        self::assertSame(['Field "city": "column" and "many" are exclusive: the column of the values is many.column.'], DefinitionValidator::validate($index));
    }

    public function testACjkFieldAfterAPlainOneIsStillChecked(): void
    {
        $index = new IndexDefinition(
            name: 'zh',
            source: Source::table('zh'),
            fields: [new FieldDefinition('title', Weight::A), new FieldDefinition('body', Weight::B, analyzer: Analyzer::Cjk)],
            text: new TextConfig('english'),
            sync: SyncMode::Manual,
        );

        self::assertSame(['Field "body": analyzer "cjk" needs the text language "simple" (bigram tokens must not be stemmed or stop-worded), the index has "english".'], DefinitionValidator::validate($index));
    }

    public function testTheTwoCjkAnalyzersCannotBeMixedButEitherAloneIsFine(): void
    {
        $mixed = 'The analyzers "cjk" and "cjk_zh" cannot be mixed in one index: the index folds its query words one way, so use "cjk_zh" on every Chinese-capable field or "cjk" on all of them.';
        $make = static function (Analyzer ...$analyzers): IndexDefinition {
            $fields = [];
            foreach ($analyzers as $i => $a) {
                $fields[] = new FieldDefinition('f' . $i, Weight::B, analyzer: $a);
            }

            return new IndexDefinition(name: 'zh', source: Source::table('zh'), fields: $fields, text: new TextConfig('simple'), sync: SyncMode::Manual);
        };

        self::assertSame([$mixed], DefinitionValidator::validate($make(Analyzer::Cjk, Analyzer::CjkZh)));
        self::assertSame([], DefinitionValidator::validate($make(Analyzer::Cjk, Analyzer::Cjk)));
        self::assertSame([], DefinitionValidator::validate($make(Analyzer::CjkZh, Analyzer::None)));
        self::assertSame([], DefinitionValidator::validate($make(Analyzer::None, Analyzer::CjkZh)));
        self::assertSame([], DefinitionValidator::validate($make(Analyzer::Cjk, Analyzer::None)));
    }

    public function testEveryManyFieldAndFilterIsCheckedAgainstTheIdNotOnlyTheFirst(): void
    {
        $source = Source::table('order_line')->withKey(CompositeKey::of(['order_id', 'line_no'], IdType::Int));
        $index = new IndexDefinition(
            name: 'lines',
            source: $source,
            fields: [new FieldDefinition('name', Weight::A), new FieldDefinition('tag', Weight::B, many: new ManyValues('tags', ['order_id', 'line_no'], 'tag')), new FieldDefinition('note', Weight::C, many: new ManyValues('notes', 'order_id', 'note'))],
            sync: SyncMode::Manual,
        );

        self::assertSame(['Field "note": many "key" pairs with the parts of the id by position, so it must name 2 columns of "notes" (one per id part: order_id, line_no).'], DefinitionValidator::validate($index));
    }

    public function testAManyFilterAfterAPlainOneIsStillChecked(): void
    {
        $index = new IndexDefinition(
            name: 'customers',
            source: Source::table('customer'),
            fields: [new FieldDefinition('name', Weight::A)],
            filters: [new FilterDefinition('status', FilterType::String), new FilterDefinition('city', FilterType::String, column: 'town', many: new ManyValues('address', 'customer_id', 'city'))],
            sync: SyncMode::Manual,
        );

        self::assertSame(['Filter "city": "column" and "many" are exclusive: the column of the values is many.column.'], DefinitionValidator::validate($index));
    }

    public function testFiftyReturnableColumnsAreAllowedAndFiftyOneAreNot(): void
    {
        $fifty = array_map(static fn(int $i): string => 'c' . $i, range(1, 50));

        self::assertSame([], self::single(Source::table('t'), [], $fifty));
        self::assertSame(['At most 50 returnable columns are allowed, got 51.'], self::single(Source::table('t'), [], [...$fifty, 'c51']));
    }

    public function testASourceQueryMustStartWithSelectOrWith(): void
    {
        self::assertSame(['Source query must be a SELECT (or WITH ... SELECT) statement.'], self::single(Source::query('UPDATE t SET a = 1 -- not a select')));
        self::assertSame([], self::single(Source::query("  \n WITH x AS (SELECT 1 AS id) SELECT id FROM x")));
    }

    public function testACompositeIdOfASourceIsNamedWithTheSourceLabel(): void
    {
        $violations = self::multi([new IndexSource('line', Source::table('order_line')->withKey(CompositeKey::of(['order_id', 'bad col'], IdType::Int)))]);

        self::assertSame(['Source "line": Id part "bad col" is not a valid column name.'], $violations);
    }

    public function testACompositeIdHasAtMostEightParts(): void
    {
        $eight = array_map(static fn(int $i): string => 'p' . $i, range(1, 8));

        self::assertSame([], self::single(Source::table('t')->withKey(CompositeKey::of($eight, IdType::Int)), [new Watch('t', 'SELECT ' . implode(', ', array_map(static fn(string $c): string => ':' . $c, $eight)), 'p1', null, null, $eight)]));
        self::assertSame(['Id has 9 parts: a composite key has at most 8.'], self::single(Source::table('t')->withKey(CompositeKey::of([...$eight, 'p9'], IdType::Int))));
    }

    public function testTheWrongColumnCountOfAWatchIsNamedWithTheSourceLabel(): void
    {
        $violations = self::multi([new IndexSource('line', Source::table('order_line')->withKey(CompositeKey::of(['order_id', 'line_no'], IdType::Int)), [new Watch('order_line', 'SELECT :order_id', 'order_id')])]);

        self::assertSame([
            'Source "line": Watch on "order_line": affectedIds must be a SELECT containing ":id" exactly once, e.g. "SELECT id FROM product WHERE brand_id = :id".',
            'Source "line": Watch on "order_line": "SELECT :order_id" returns 1 column(s) but a document id has 2 (order_id, line_no): select one column per id part, in the order of the id.',
        ], $violations);
    }

    public function testOnlyAWatchThatStartsWithSelectIsCountedOrAccepted(): void
    {
        $source = Source::table('order_line')->withKey(CompositeKey::of(['order_id', 'line_no'], IdType::Int));

        self::assertSame(
            ['Watch on "order_line": affectedIds must be a SELECT containing ":id" exactly once, e.g. "SELECT id FROM product WHERE brand_id = :id".'],
            self::single($source, [new Watch('order_line', 'WITH x AS (SELECT 1) SELECT :id', 'order_id')]),
        );
        self::assertSame(
            ['Watch on "order_line": affectedIds must be a SELECT that binds the key columns of the changed row by name, e.g. "SELECT :order_id, :line_no".'],
            self::single($source, [new Watch('order_line', 'DELETE select :order_id, :line_no', 'order_id', null, null, ['order_id', 'line_no'])]),
        );
    }
}
