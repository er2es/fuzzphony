<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Postgres;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Schema\OpenClass;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use PHPUnit\Framework\TestCase;

/**
 * What a `contains` field adds to the sidecar: its normalised text in a `z_` column of its own and one trigram index over the columns of
 * all such fields. It takes no part in `fz`, so a typo-tolerant search does not see it.
 */
final class ContainsSchemaTest extends TestCase
{
    /** @param list<string> $contains */
    private static function index(array $contains, string $name = 'customers'): IndexDefinition
    {
        return IndexDefinition::builder($name)->fromTable('customer')
            ->field('name', 'A', fuzzy: true, contains: in_array('name', $contains, true))
            ->field('number', 'B', code: true, contains: in_array('number', $contains, true))
            ->field('note', 'D', contains: in_array('note', $contains, true))
            ->sync('manual')
            ->build();
    }

    public function testOneIndexOverTheOwnColumnsOfAllContainsFields(): void
    {
        $generator = new PostgresSchemaGenerator();
        $definition = 'USING gin ("z_name" "public".gin_trgm_ops, "z_note" "public".gin_trgm_ops)';
        $name = 'fuzzphony_customers__contains_fld_fz_' . hash('crc32b', $definition);

        self::assertSame(
            ['fuzzphony_customers__tsv' => 'USING gin (tsv)', 'fuzzphony_customers__fz' => 'USING gin (fz "public".gin_trgm_ops)', $name => $definition],
            $generator->indexes(self::index(['name', 'note'])),
        );
        self::assertStringContainsString(
            sprintf('CREATE INDEX CONCURRENTLY IF NOT EXISTS "%s" ON "public"."fuzzphony_customers" %s', $name, $definition),
            $generator->index(self::index(['name', 'note']))->toSql(),
        );
        self::assertStringContainsString(sprintf('ON "public"."fuzzphony_customers__next" %s', $definition), implode("\n", $generator->shadowIndexes(self::index(['name', 'note']))));
        self::assertSame(['fuzzphony_customers__tsv', 'fuzzphony_customers__fz'], array_keys($generator->indexes(self::index([]))), 'opt-in');
    }

    public function testTheTextIsStoredInAColumnOfItsOwnAndLeftOutOfTheTypoTolerantText(): void
    {
        $generator = new PostgresSchemaGenerator();
        $columns = $generator->columns(self::index(['name', 'note']));
        self::assertSame("text NOT NULL DEFAULT ''", $columns['z_name']);
        self::assertSame("text NOT NULL DEFAULT ''", $columns['z_note']);
        self::assertArrayNotHasKey('z_number', $columns);

        $names = new Names();
        self::assertSame(['z_name' => 'exact'], $names->sharedColumns(self::index([])));
        self::assertSame([], $names->sharedColumns(self::index(['name'])), 'an index can only be over a column that holds the text');
        self::assertSame('s."z_name"', $names->fieldFuzzy(self::index(['name']), 'name'));

        $sql = $generator->index(self::index(['name', 'note']))->toSql();
        self::assertStringContainsString('"public"."fuzzphony_norm"(doc."fld_name"::text) AS nz0', $sql);
        self::assertStringContainsString('"public"."fuzzphony_norm"(doc."fld_note"::text) AS nz2', $sql);
        self::assertStringContainsString("coalesce(concat_ws(' ', v.nz0), '')", $sql, 'fz holds the fuzzy field alone');
        self::assertStringContainsString("coalesce(v.nz2, '')", $sql);
    }

    public function testASearchSendsTheSameStatements(): void
    {
        $statements = static function (IndexDefinition $index): array {
            $connection = new ScriptedConnection();
            new Fuzzphony(new PostgresEngine($connection), new IndexRegistry([$index]))->in('customers')->query('wagnr note:ketle inv-7')->get();

            return [$connection->log, $connection->params];
        };

        $without = $statements(self::index([]));
        self::assertStringContainsString('<%', json_encode($without, JSON_THROW_ON_ERROR), 'the typo-tolerant part is among them');
        self::assertSame($without, $statements(self::index(['number', 'note'])));
    }

    /** The primary field's text is the exact column too: it is computed once, also when the field is not typo-tolerant. */
    public function testThePrimaryFieldIsNormalisedOnce(): void
    {
        $index = IndexDefinition::builder('customers')->fromTable('customer')->field('number', 'A', contains: true)->field('name', 'B', fuzzy: true)->sync('manual')->build();
        $sql = new PostgresSchemaGenerator()->index($index)->toSql();

        // the plan has two refresh functions, the live one and the one of a rebuild
        self::assertSame(2, substr_count($sql, '"public"."fuzzphony_norm"(doc."fld_number"::text)'));
        self::assertSame(4, substr_count($sql, "coalesce(v.nz0, '')"), 'exact and z_number');
        self::assertSame(['z_name' => 'fz'], new Names()->sharedColumns($index), 'the only fuzzy field still shares fz');
    }

    /**
     * The name ends like a per-field trigram index's, with a hash of the definition: another set of fields is another index, and the
     * statement every plan has for obsolete open-class indexes drops the old one, also when no field is `contains` any more.
     */
    public function testAnotherSetOfFieldsIsAnotherIndexAndTheOldOneIsDropped(): void
    {
        $generator = new PostgresSchemaGenerator();
        $name = static fn(IndexDefinition $index): string => array_find(array_keys($generator->indexes($index)), static fn(string $n): bool => str_contains($n, 'contains')) ?? '';
        $one = $name(self::index(['name']));
        $two = $name(self::index(['name', 'note']));

        self::assertNotSame($one, $two);
        self::assertTrue(OpenClass::isOpenClassName($one));
        self::assertSame([$two], OpenClass::expectedNames(self::index(['name', 'note']), new Names()));
        self::assertSame([], OpenClass::expectedNames(self::index([]), new Names()));
    }

    public function testALongIndexNameKeepsTheEndThatTellsWhatTheIndexIs(): void
    {
        $generator = new PostgresSchemaGenerator();
        $names = [];
        foreach (['a', 'b'] as $last) {
            $name = array_find(array_keys($generator->indexes(self::index(['note'], str_repeat('x', 40) . $last))), static fn(string $n): bool => str_contains($n, 'contains')) ?? '';
            self::assertLessThanOrEqual(Names::MAX_IDENTIFIER_BYTES, strlen($name));
            self::assertTrue(OpenClass::isOpenClassName($name), $name);
            $names[] = $name;
        }
        self::assertNotSame($names[0], $names[1]);
    }
}
