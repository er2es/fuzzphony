<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Dedupe\BlockKeys;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use PHPUnit\Framework\TestCase;

/** The set-based block keys of dedupe: the variants a duplicate keeps a key through, the frequent-value guards, the year split. */
final class BlockKeysTest extends TestCase
{
    /** @param array<string, mixed> $profile */
    private static function keys(array $profile): BlockKeys
    {
        $definition = ProfileLoader::fromArray('p', $profile + ['index' => 'i', 'locales' => ['hu', 'en']]);

        return new BlockKeys($definition, PackLoader::load($definition->locales));
    }

    /**
     * @param list<array{int, string, string}> $a
     * @param list<array{int, string, string}> $b
     */
    private static function share(array $a, array $b): bool
    {
        $left = array_map(static fn(array $k): string => $k[0] . '|' . $k[1], $a);

        return array_intersect($left, array_map(static fn(array $k): string => $k[0] . '|' . $k[1], $b)) !== [];
    }

    public function testAPersonKeepsAKeyThroughTyposOrderNicknamesAndTheMarriedForm(): void
    {
        $keys = self::keys([
            'compare' => ['name' => ['comparator' => 'person_name', 'also_against' => 'birth_name'], 'birth_date' => 'date', 'tax_id' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_id']],
            'block' => ['tax_id', ['key' => 'birth_date', 'swapped' => true, 'with' => 'name'], 'name'],
        ]);
        $base = $keys->of(['name' => 'kovacs janos', 'birth_date' => '1975-03-12', 'tax_id' => null]);
        self::assertTrue(self::share($base, $keys->of(['name' => 'kovacs janis', 'birth_date' => null, 'tax_id' => null])), 'typo after the third letter of the given name');
        self::assertTrue(self::share($base, $keys->of(['name' => 'kovach janos', 'birth_date' => null, 'tax_id' => null])), 'typo in the family name');
        self::assertTrue(self::share($base, $keys->of(['name' => 'janos kovacs', 'birth_date' => null, 'tax_id' => null])), 'order swapped');
        self::assertTrue(self::share($base, $keys->of(['name' => 'kovacs jani', 'birth_date' => null, 'tax_id' => null])), 'nickname');
        self::assertTrue(self::share($base, $keys->of(['name' => 'xyz abc', 'birth_date' => '1976-12-03', 'tax_id' => null], ['name' => 'kovacs janos'])), 'day/month swap and a year off, through the birth name');
        self::assertFalse(self::share($base, $keys->of(['name' => 'nagy eva', 'birth_date' => '1980-01-01', 'tax_id' => null])));

        $married = $keys->of(['name' => 'kovacsne nagy eva', 'birth_date' => null, 'tax_id' => null]);
        self::assertTrue(self::share($married, $keys->of(['name' => 'nagy eva', 'birth_date' => null, 'tax_id' => null])), 'the birth name of a married form');
        // the year is the sub part (the split of a giant block), not the key
        $dated = array_values(array_filter($base, static fn(array $k): bool => $k[0] === 4));
        self::assertNotSame([], $dated);
        self::assertSame('1975', $dated[0][2]);
    }

    public function testIdentifiersAndTheirCoresAreKeysUnlessTooShortOrRepeated(): void
    {
        $keys = self::keys(['compare' => ['tax' => ['comparator' => 'identifier', 'scheme' => 'hu.tax_number'], 'code' => 'exact', 'city' => 'place', 'name' => 'company_name'], 'block' => ['tax', 'code', 'city', 'name']]);
        $row = $keys->of(['tax' => '12345676-2-41', 'code' => 'AB-1234', 'city' => 'budapest', 'name' => 'pannon tanacsado kft']);
        $kinds = array_count_values(array_map(static fn(array $k): int => $k[0], $row));
        self::assertSame(1, $kinds[0] ?? 0, 'the normalised tax number');
        self::assertSame(1, $kinds[1] ?? 0, 'its 8-digit core');
        self::assertSame(1, $kinds[4] ?? 0, 'the exact code');
        self::assertSame(1, $kinds[10] ?? 0, 'one long place token alone');
        self::assertTrue(self::share($row, $keys->of(['tax' => null, 'code' => null, 'city' => null, 'name' => 'Pannon Tanácsadó Zrt'])), 'the company core, legal form ignored');
        self::assertSame([], $keys->of(['tax' => '000', 'code' => '1111111', 'city' => 'bp', 'name' => 'kft']), 'placeholders and short values are no keys');
        self::assertSame([], $keys->of([]));
    }

    public function testADateAloneKeysTheFullDateAndAPartialDateNothing(): void
    {
        $keys = self::keys(['compare' => ['d' => 'date', 'n' => 'string'], 'block' => ['d', 'n']]);
        self::assertSame([[0, '19750312', ''], [4, 'one two', '1975'], [5, 'one two', '1975']], $keys->of(['d' => '1975-03-12', 'n' => 'two one']));
        self::assertSame([], $keys->of(['d' => '1975', 'n' => 'x']));
        $swapped = self::keys(['compare' => ['d' => 'date'], 'block' => [['key' => 'd', 'swapped' => true]]]);
        self::assertSame($swapped->of(['d' => '1975-12-03']), $swapped->of(['d' => '1975-03-12']));
    }

    public function testTheLaterReleasesNamesAreReserved(): void
    {
        $names = new Names();
        self::assertSame('fuzzphony_lk_person__pairs', $names->linkageDedupeName('person', 'pairs'));
        self::assertSame('"public"."fuzzphony_lk_person__pairs"', $names->linkageDedupe('person', 'pairs'));
        self::assertLessThanOrEqual(63, strlen($names->linkageDedupeName(str_repeat('a', 41), 'decision_log')));
        $this->expectException(\LogicException::class);
        $names->linkageDedupeName('person', 'golden_override');
    }
}
