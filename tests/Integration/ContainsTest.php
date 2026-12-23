<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\ContainsSql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The lookup of the `contains` fields on 50 000 documents: it returns, row by row, what LIKE returns on the source column without accents
 * and in lower case, and it is answered from the index. The table is only read, so it is built once.
 */
final class ContainsTest extends TestCase
{
    private const int ROWS = 50_000;

    private static Connection $connection;
    private static IndexDefinition $index;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        self::drop();
        self::$connection->execute('CREATE TABLE fz_contains_doc (id integer PRIMARY KEY, name text NOT NULL, number text NOT NULL, note text)');
        self::$connection->execute(sprintf(<<<'SQL'
            INSERT INTO fz_contains_doc
            SELECT i,
                   (ARRAY['Ágnes', 'Björn', 'Çelik', 'Dvořák', 'Łukasz', 'Müller', 'Nagy', 'O''Brien', 'Strauß', 'Wagner', 'Søren'])[1 + i %% 11]
                     || ' ' || (ARRAY['Kovács', 'Smith', 'Øster', 'van der Berg', 'Vörös', 'Garner', 'Ångström'])[1 + i %% 7] || ' ' || substr(md5(i::text), 1, 7),
                   'INV-' || lpad((i * 7 %% 100000)::text, 6, '0') || '/' || chr(65 + i %% 26),
                   CASE WHEN i %% 9 = 0 THEN NULL ELSE 'Remark ' || md5('n' || i) || (ARRAY['', ' 100%%_sure', ' C:\temp\new', ' "quoted" it''s', ' a%%b a_b', ' axxb', ' a\b a\%%b'])[1 + i %% 13 %% 7] END
            FROM generate_series(1, %d) AS i
            SQL, self::ROWS));
        self::$index = IndexDefinition::builder('contains_doc')->fromTable('fz_contains_doc')
            ->field('name', 'A', fuzzy: true, contains: true)
            ->field('number', 'B', code: true, contains: true)
            ->field('note', 'D', contains: true)
            ->sync('manual')
            ->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine(self::$connection), new IndexRegistry([self::$index]));
        $fuzzphony->schema()->apply(self::$connection);
        $fuzzphony->reindex('contains_doc');
        self::$connection->execute('ANALYZE fz_contains_doc');
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::drop();
    }

    private static function drop(): void
    {
        self::$connection->execute('DROP TABLE IF EXISTS fz_contains_doc, fuzzphony_contains_doc, fuzzphony_contains_doc__vocab, fuzzphony_contains_doc__next, fuzzphony_contains_doc__changes CASCADE');
    }

    /** @return iterable<string, array{string}> */
    public static function words(): iterable
    {
        foreach (['agn', 'ÁGN', 'gne', 'öRn', 'orn', 'vořá', 'uKa', 'straß', 'ss', 'öst', 'ngs', 'garne', 'c3f', '0042', 'a', '7', 'sure', 'zzzzz', 'remark'] as $word) {
            yield $word => [$word];
        }
    }

    #[DataProvider('words')]
    public function testAPartOfAWordFindsExactlyTheRowsThatLikeFinds(string $word): void
    {
        foreach (['name', 'number', 'note'] as $field) {
            self::assertSame(
                self::source(sprintf("lower(unaccent(%s)) LIKE '%%' || lower(unaccent(:word)) || '%%'", $field), ['word' => $word]),
                self::found([$field], $word),
                $field,
            );
        }
    }

    /** @return iterable<string, array{string, string}> a word with signs, and the same as a regular expression on the text without accents */
    public static function wordsWithSigns(): iterable
    {
        yield 'percent and underscore are no wildcards' => ['100%_s', '100[^[:alnum:]]+s'];
        yield 'percent' => ['a%b', 'a[^[:alnum:]]+b'];
        yield 'underscore' => ['A_b', 'a[^[:alnum:]]+b'];
        yield 'backslash' => ['temp\\ne', 'temp[^[:alnum:]]+ne'];
        yield 'an escaped percent' => ['a\\%b', 'a[^[:alnum:]]+b'];
        yield 'a backslash at the end' => ['temp\\', 'temp'];
        yield 'a single quote' => ["o'brie", 'o[^[:alnum:]]+brie'];
        yield 'double quotes' => ['"quoted"', 'quoted'];
        yield 'a dash and a slash' => ['v-000007/', 'v[^[:alnum:]]+000007'];
        yield 'two words' => ['gner Ång', 'gner[^[:alnum:]]+ang'];
    }

    /** Signs are not stored: between two letters any run of signs is as good as another, and around the word they are left out. */
    #[DataProvider('wordsWithSigns')]
    public function testSignsInAWordStandForAnyRunOfSigns(string $word, string $pattern): void
    {
        $all = [];
        foreach (['name', 'number', 'note'] as $field) {
            $found = self::found([$field], $word);
            self::assertSame(self::source(sprintf('lower(unaccent(%s)) ~ :pattern', $field), ['pattern' => $pattern]), $found, $field);
            $literal = self::source(sprintf('position(lower(unaccent(:word)) IN lower(unaccent(%s))) > 0', $field), ['word' => $word]);
            self::assertSame([], array_values(array_diff($literal, $found)), 'no row that has the word as it is typed is missing');
            array_push($all, ...$literal);
        }
        self::assertNotSame([], $all, 'the word is in the data');
    }

    public function testAWordWithoutALetterOrDigitFindsNothing(): void
    {
        foreach (['', ' ', '%', '_', '%%%', '\\', "'", '"', '\\%', '- / -', "\u{301}"] as $word) {
            self::assertSame([], self::found(['name', 'number', 'note'], $word), json_encode($word, JSON_THROW_ON_ERROR));
        }
        self::assertSame([], self::ids([['term' => ':w0', 'fields' => ['name']], ['term' => 'NULL', 'fields' => ['name']]], ['w0' => 'agn']), 'every word must be found');
    }

    /** Each word in any of its own fields, all words in the document: the fields of one word are not the fields of another. */
    public function testEveryWordIsLookedUpInItsOwnFields(): void
    {
        self::assertSame(
            self::source("lower(unaccent(name)) LIKE '%gner%' AND (lower(unaccent(name)) LIKE '%ab1%' OR lower(unaccent(note)) LIKE '%ab1%') AND lower(unaccent(number)) LIKE '%7%'"),
            $found = self::ids([
                ['term' => ':w0', 'fields' => ['name']],
                ['term' => ':w1', 'fields' => ['name', 'note']],
                ['term' => ':w2', 'fields' => ['number']],
            ], ['w0' => 'gner', 'w1' => 'AB1', 'w2' => '7']),
        );
        self::assertNotSame([], $found);
    }

    public function testAFragmentOfThreeLettersIsAnsweredFromTheIndex(): void
    {
        $name = array_find(array_keys(new PostgresEngine(self::$connection)->schemaGenerator()->indexes(self::$index)), static fn(string $n): bool => str_contains($n, 'contains_fld_fz'));
        self::assertNotNull($name);
        $sql = ContainsSql::ids(self::$index, new Names(), [['term' => ':w0', 'fields' => ['name', 'number', 'note']], ['term' => ':w1', 'fields' => ['name']]], 'integer');

        foreach (['the lookup' => $sql, 'inside a query on the entity' => 'SELECT d.id FROM fz_contains_doc AS d WHERE d.id = ANY (' . $sql . ')'] as $what => $statement) {
            $plan = implode("\n", array_map(Coerce::str(...), array_column(self::$connection->fetchAll('EXPLAIN (ANALYZE, COSTS OFF, TIMING OFF) ' . $statement, ['w0' => 'c3f', 'w1' => 'gne']), 'QUERY PLAN')));
            self::assertStringContainsString('Bitmap Index Scan on ' . $name, $plan, $what);
            self::assertStringNotContainsString('Seq Scan on fuzzphony_contains_doc', $plan, $what);
        }
    }

    /**
     * @param list<string> $fields
     *
     * @return list<int>
     */
    private static function found(array $fields, string $word): array
    {
        return self::ids([['term' => ':w0', 'fields' => $fields]], ['w0' => $word]);
    }

    /**
     * @param list<array{term: string, fields: list<string>}> $words
     * @param array<string, string>                           $params
     *
     * @return list<int>
     */
    private static function ids(array $words, array $params): array
    {
        return self::sorted(self::$connection->fetchAll(ContainsSql::ids(self::$index, new Names(), $words, 'integer'), $params));
    }

    /**
     * @param array<string, string> $params
     *
     * @return list<int> the rows of the source table, tested one by one
     */
    private static function source(string $condition, array $params = []): array
    {
        return self::sorted(self::$connection->fetchAll('SELECT id FROM fz_contains_doc WHERE ' . $condition, $params));
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<int>
     */
    private static function sorted(array $rows): array
    {
        $ids = array_map(static fn(array $row): int => Coerce::int(array_first($row)), $rows);
        sort($ids);

        return $ids;
    }
}
