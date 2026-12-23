<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Postgres;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Engine\Postgres\Sql\ContainsSql;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ContainsSqlTest extends TestCase
{
    private const string NAME = <<<'SQL'
        '%' || replace(replace(replace(nullif("public"."fuzzphony_norm"({name}), ''), E'\\', E'\\\\'), '%', E'\\%'), '_', E'\\_') || '%'
        SQL;

    private static function index(bool $cjk = false): IndexDefinition
    {
        $builder = IndexDefinition::builder('customers')->fromTable('customer')->language('simple')
            ->field('name', 'A', fuzzy: true, contains: true)
            ->field('number', 'B', contains: true)
            ->field('city', 'C', fuzzy: true)
            ->sync('manual');

        return ($cjk ? $builder->field('name_ja', 'B', analyzer: 'cjk') : $builder)->build();
    }

    public function testEveryWordMustBeInOneOfItsFields(): void
    {
        $sql = ContainsSql::ids(self::index(), new Names(), [
            ['term' => '{name}', 'fields' => ['name', 'number']],
            ['term' => ':second', 'fields' => ['number']],
        ], 'integer');

        self::assertSame(
            'SELECT CAST(s.id AS integer) FROM "public"."fuzzphony_customers" AS s WHERE (s."z_name" LIKE ' . self::NAME . ' OR s."z_number" LIKE ' . self::NAME . ')'
            . ' AND (s."z_number" LIKE ' . str_replace('{name}', ':second', self::NAME) . ')',
            $sql,
        );
    }

    public function testOneOfSeveralWordsIsEnough(): void
    {
        self::assertSame(
            <<<'SQL'
                SELECT CAST(s.id AS integer) FROM "public"."fuzzphony_customers" AS s WHERE (s."z_name" LIKE ANY (string_to_array('%' || replace(nullif("public"."fuzzphony_norm"({names}), ''), ' ', '% %') || '%', ' ')))
                SQL,
            ContainsSql::ids(self::index(), new Names(), [['term' => '{names}', 'fields' => ['name'], 'any' => true]], 'integer'),
        );
    }

    public function testNothingToLookForOrNowhereToLookFindsNothing(): void
    {
        self::assertStringEndsWith(' AS s WHERE false', ContainsSql::ids(self::index(), new Names(), [], 'bigint'));
        self::assertStringEndsWith(' AND (false)', ContainsSql::ids(self::index(), new Names(), [['term' => ':a', 'fields' => ['name']], ['term' => ':b', 'fields' => []]], 'bigint'));
    }

    /** The column of a field without the option may be missing, or empty where another column holds its text: never searched in silence. */
    #[TestWith(['city'])]
    #[TestWith(['nickname'])]
    public function testAFieldWithoutTheOptionIsAnError(string $field): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('"%s" is not a contains field of the index "customers".', $field));
        ContainsSql::ids(self::index(), new Names(), [['term' => ':a', 'fields' => ['name', $field]]], 'bigint');
    }

    /** The word is normalised by the function that normalised the stored text. */
    public function testItFollowsTheNormaliserAndTheSchemaOfTheIndex(): void
    {
        $words = [['term' => ':a', 'fields' => ['name']]];

        self::assertStringContainsString('"public"."fuzzphony_norm_cjk"(:a)', ContainsSql::ids(self::index(true), new Names(), $words, 'bigint'));
        $sql = ContainsSql::ids(self::index(), new Names('ext', 'fz'), $words, 'bigint');
        self::assertStringContainsString('FROM "fz"."fuzzphony_customers" AS s', $sql);
        self::assertStringContainsString('"fz"."fuzzphony_norm"(:a)', $sql);
    }
}
