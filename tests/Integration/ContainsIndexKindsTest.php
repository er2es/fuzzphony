<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexBuilder;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\ContainsSql;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** `contains` in the other kinds of index, and next to the searches that do not use it. */
final class ContainsIndexKindsTest extends TestCase
{
    /** As long as an index name may be: every object name that is made from it is shortened. */
    private const string LONG = 'ck_an_index_name_as_long_as_the_library_allows_1';

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->drop();
        $this->connection->execute('CREATE TABLE fz_ck_order (id bigint PRIMARY KEY, title text NOT NULL)');
        $this->connection->execute('CREATE TABLE fz_ck_line (order_id bigint, line_no integer, label text NOT NULL, PRIMARY KEY (order_id, line_no))');
        $this->connection->execute("INSERT INTO fz_ck_order VALUES (7, 'Wagner overture'), (8, 'Verdi')");
        $this->connection->execute("INSERT INTO fz_ck_line VALUES (10, 1, 'blue widget'), (10, 2, 'signed poster'), (11, 1, 'green gadget')");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS fz_ck_order, fz_ck_line, fz_ck_item CASCADE');
        foreach ($this->connection->fetchAll("SELECT relname FROM pg_class WHERE relkind = 'r' AND relname ~ '^fuzzphony_ck'") as $table) {
            $this->connection->execute('DROP TABLE ' . Coerce::str($table['relname']) . ' CASCADE');
        }
    }

    private function install(IndexBuilder $builder): Fuzzphony
    {
        $definition = $builder->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$definition]));
        $fuzzphony->schema()->apply($this->connection);
        $fuzzphony->reindex($definition->name);
        self::assertSame([], array_values(array_filter($fuzzphony->inspect($definition->name)->checks, static fn(Check $c): bool => $c->status === CheckStatus::Error)));

        return $fuzzphony;
    }

    /**
     * @param list<string> $fields
     *
     * @return list<string>
     */
    private function found(IndexDefinition $index, array $fields, string $word): array
    {
        $rows = $this->connection->fetchAll(ContainsSql::ids($index, new Names(), [['term' => ':w', 'fields' => $fields]], 'text') . ' ORDER BY 1', ['w' => $word]);

        return array_map(static fn(array $row): string => Coerce::str($row['id']), $rows);
    }

    public function testACompositeIdIsReturnedAsItsKeyAndFollowsTheSource(): void
    {
        $index = $this->install(IndexDefinition::builder('ck')->fromTable('fz_ck_line', ['order_id', 'line_no'])->field('label', 'A', contains: true)->sync('trigger'))->definition('ck');

        self::assertSame(['10|1', '11|1'], $this->found($index, ['label'], 'dget'));
        $this->connection->execute("UPDATE fz_ck_line SET label = 'yellow poster' WHERE order_id = 11");
        self::assertSame(['10|1'], $this->found($index, ['label'], 'dget'));
        self::assertSame(['10|2', '11|1'], $this->found($index, ['label'], 'oste'));
    }

    public function testSeveralSourcesAreFoundByTheirKeys(): void
    {
        $index = $this->install(IndexDefinition::builder('ck')
            ->source('order', 'SELECT id, title FROM fz_ck_order')
            ->source('line', 'SELECT order_id, line_no, label AS title FROM fz_ck_line', idColumn: ['order_id', 'line_no'])
            ->field('title', 'A', fuzzy: true, contains: true)
            ->sync('manual'))->definition('ck');

        self::assertSame(['line:10|2'], $this->found($index, ['title'], 'igne'));
        self::assertSame(['line:10|2', 'order:7'], $this->found($index, ['title'], 'gne'));
    }

    /** An index with a CJK field normalises all its texts with a function of its own: the word goes through the same one. */
    public function testNextToAFieldOfCjkText(): void
    {
        $index = $this->install(IndexDefinition::builder('ck')->fromQuery("SELECT id, title, '東京' AS title_ja FROM fz_ck_order")->language('simple')
            ->field('title', 'A', contains: true)->field('title_ja', 'B', analyzer: 'cjk')->sync('manual'))->definition('ck');

        self::assertSame(['7'], $this->found($index, ['title'], 'GNE'));
        self::assertSame(['7'], $this->found($index, ['title'], 'ＧＮＥ'), 'full-width letters are folded in the text and in the word');
    }

    public function testALongIndexNameSurvivesTheRebuildAndASecondApply(): void
    {
        $fuzzphony = $this->install(IndexDefinition::builder(self::LONG)->fromTable('fz_ck_order')->field('title', 'A', contains: true)->sync('manual'));
        $indexes = fn(): array => array_column($this->connection->fetchAll("SELECT indexname FROM pg_indexes WHERE tablename = 'fuzzphony_" . self::LONG . "' ORDER BY indexname"), 'indexname');
        $before = $indexes();
        self::assertCount(1, array_filter($before, static fn(mixed $name): bool => preg_match('/__contains_fld_fz_[0-9a-f]{8}$/', Coerce::str($name)) === 1));

        $fuzzphony->schema()->apply($this->connection);
        self::assertSame($before, $indexes());
        self::assertTrue($fuzzphony->reindex(self::LONG)->swapped);
        self::assertSame($before, $indexes());
        self::assertSame(['7'], $this->found($fuzzphony->definition(self::LONG), ['title'], 'gne'));
    }

    /**
     * The option adds a column and an index and nothing else: the texts a search reads, the words it corrects typos with, and every hit
     * with its score are the same as without it, for a field that is typo-tolerant and for one that is not.
     *
     * @param list<string> $contains
     */
    #[TestWith([['number', 'note']])]
    #[TestWith([['name', 'number', 'note']])]
    public function testEveryOtherSearchStaysAsItWas(array $contains): void
    {
        $this->connection->execute(<<<'SQL'
            CREATE TABLE fz_ck_item AS
            SELECT i AS id,
                   (ARRAY['Ágnes', 'Björn', 'Çelik', 'Dvořák', 'Müller', 'Nagy', 'Wagner', 'Garner'])[1 + i % 8] || ' ' || (ARRAY['Kovács', 'Smith', 'van der Berg'])[1 + i % 3] AS name,
                   'INV-' || lpad(i::text, 4, '0') AS number,
                   'Remark ' || md5(i::text) || (ARRAY[' signet', ' wagnerian', ''])[1 + i % 3] AS note
            FROM generate_series(1, 2000) AS i
            SQL);
        $this->connection->execute('ALTER TABLE fz_ck_item ADD PRIMARY KEY (id)');
        $builder = static fn(array $contains): IndexBuilder => IndexDefinition::builder('ck')->fromTable('fz_ck_item')
            ->field('name', 'A', fuzzy: true, contains: in_array('name', $contains, true))
            ->field('number', 'B', code: true, contains: in_array('number', $contains, true))
            ->field('note', 'D', contains: in_array('note', $contains, true))
            ->sync('manual');
        $stored = fn(): array => [
            $this->connection->fetchAll('SELECT id, tsv, tsv_capped, fz, exact, t_name, t_number, t_note FROM fuzzphony_ck ORDER BY id'),
            $this->connection->fetchAll('SELECT * FROM fuzzphony_ck__vocab ORDER BY word'),
        ];
        $queries = ['wagner', 'wagnr', 'gner', 'agne', 'müler smith', 'name:kovcs', 'name:gne', 'note:signet', 'note:signt', 'note:igne', 'sign', '"van der berg"', 'inv-0042', 'inv 42', 'remark -wagner', 'nv-00', 'wagnerian'];
        $searches = static function (Fuzzphony $fuzzphony) use ($queries): array {
            $hits = [];
            foreach ($queries as $query) {
                foreach ([null, ['name'], ['note', 'number']] as $only) {
                    $search = $fuzzphony->in('ck')->query($query)->limit(50);
                    $result = ($only === null ? $search : $search->restrictedToFields(...$only))->get();
                    $hits[$query . ' ' . implode(',', $only ?? [])] = [$result->total, array_map(static fn($hit): array => $hit->toArray(), $result->hits)];
                }
            }

            return $hits;
        };

        $without = $this->install($builder([]));
        $texts = $stored();
        $hits = $searches($without);
        $with = $this->install($builder($contains));

        self::assertSame($texts, $stored());
        self::assertSame($hits, $searches($with));
        self::assertSame([0, []], $hits['note:igne '] ?? null, 'a normal search does not find a part of a word');
        self::assertCount(666, $this->found($with->definition('ck'), ['note'], 'igne'));
    }
}
