<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle\EasyAdmin;

use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Expr\Orx;
use Fuzzphony\Bundle\EasyAdmin\Lookup;
use Fuzzphony\Bundle\EasyAdmin\SearchConditions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** EasyAdmin's own condition, with the parts the index can answer taken out of it. */
final class SearchConditionsTest extends TestCase
{
    private const array FIELDS = ['entity.name' => 'name', 'entity.sku' => 'sku', 'family.name' => 'family_name', 'entity.address.city' => 'address_city'];

    /** @return iterable<string, array{Andx|Orx, string}> */
    public static function conditions(): iterable
    {
        $name = "LOWER(CONCAT(entity.name, '')) LIKE :query_for_text_%d ESCAPE '!'";
        $sku = "LOWER(CONCAT(entity.sku, '')) LIKE :query_for_text_%d";
        $family = "LOWER(CONCAT(family.name, '')) LIKE :query_for_text_%d ESCAPE '!'";
        $city = "LOWER(CONCAT(entity.address.city, '')) LIKE :query_for_text_%d ESCAPE '!'";
        $secret = "LOWER(CONCAT(entity.secret, '')) LIKE :query_for_text_%d ESCAPE '!'";
        $price = 'entity.price = :query_for_numbers_%d';
        $id = 'entity.id = :query_for_numbers_%d';
        $term = static fn(int $no, string ...$parts): Orx => new Orx(array_map(static fn(string $p): string => sprintf($p, $no), $parts));

        yield 'one word: one lookup' => [new Andx([$term(1, $name, $sku, $family, $city)]), '[text_1: name,sku,family_name,address_city]'];
        yield 'every word must be found: one lookup' => [new Andx([$term(1, $name, $sku), $term(2, $name, $sku)]), '[text_1: name,sku & text_2: name,sku]'];
        yield 'any word: one lookup' => [new Orx([$term(1, $name), $term(2, $name)]), '[text_1: name | text_2: name]'];
        yield 'the id typed as it is' => [new Andx([$term(1, $id, $name)]), '[text_1: name | id = numbers_1]'];
        yield 'a condition the index cannot answer stays' => [new Andx([$term(1, $name, $secret, $price)]), "LOWER(CONCAT(entity.secret, '')) LIKE :query_for_text_1 ESCAPE '!' OR entity.price = :query_for_numbers_1 OR [text_1: name]"];
        yield 'a word that may be an id, among several' => [new Andx([$term(1, $name), $term(2, $id, $name)]), '[text_1: name] AND [text_2: name | id = numbers_2]'];
        yield 'a word too short for the index keeps its condition' => [new Andx([$term(3, $name)]), "LOWER(CONCAT(entity.name, '')) LIKE :query_for_text_3 ESCAPE '!'"];
        yield 'a wildcard of EasyAdmin 4 keeps its condition' => [new Andx([$term(4, $sku)]), "LOWER(CONCAT(entity.sku, '')) LIKE :query_for_text_4"];
        yield 'EasyAdmin 5 escapes it' => [new Andx([$term(4, $name)]), '[text_4: name]'];
        yield 'a condition of the application is left alone' => [new Andx([$term(1, $name), 'entity.name LIKE :mine', 'entity.id = 5']), '[text_1: name] AND entity.name LIKE :mine AND entity.id = 5'];
        yield 'no searched property' => [new Andx([new Orx(['0 = 1'])]), '0 = 1'];
    }

    #[DataProvider('conditions')]
    public function testThePartsTheIndexCanAnswerBecomeLookups(Andx|Orx $where, string $expected): void
    {
        $values = ['query_for_text_1' => '%wagner%', 'query_for_text_2' => '%4711%', 'query_for_text_3' => '%x-1%', 'query_for_text_4' => '%abc!_def%'];
        $rewritten = new SearchConditions(self::FIELDS, 'entity.id', $values)->rewrite($where, self::show(...));

        self::assertSame($expected, $rewritten instanceof Lookup ? self::show($rewritten) : (string) $rewritten);
    }

    public function testTheTypedIds(): void
    {
        $where = new Andx([new Orx(['entity.id = :query_for_numbers_1', 'entity.price = :query_for_numbers_1']), new Orx(['entity.id = :query_for_uuids_2'])]);

        self::assertSame(['query_for_numbers_1', 'query_for_uuids_2'], new SearchConditions([], 'entity.id', [])->typedIds($where));
    }

    public function testOnlyThePropertiesOfTheConditionAreItsFields(): void
    {
        $where = new Andx([new Orx(["LOWER(CONCAT(entity.sku, '')) LIKE :query_for_text_1", 'entity.name = :query_for_uuids_1', "LOWER(CONCAT(entity.skunk, '')) LIKE :query_for_text_1"])]);

        self::assertSame(['sku'], new SearchConditions(self::FIELDS, 'entity.id', [])->fields($where));
    }

    private static function show(Lookup $lookup): string
    {
        $lists = [];
        foreach ($lookup->any as $words) {
            $lists[] = implode(' & ', array_map(static fn(array $one): string => $one['parameter'] . ': ' . implode(',', $one['fields']), $words));
        }

        return str_replace('query_for_', '', '[' . implode(' | ', $lists) . ($lookup->ids === [] ? '' : ' | id = ' . implode(',', $lookup->ids)) . ']');
    }
}
