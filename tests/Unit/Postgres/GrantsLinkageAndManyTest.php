<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Postgres;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Engine\Postgres\Schema\Grant;
use Fuzzphony\Engine\Postgres\Schema\GrantRole;
use Fuzzphony\Engine\Postgres\Schema\Grants;
use Fuzzphony\Engine\Postgres\Schema\Names;
use PHPUnit\Framework\TestCase;

/** What each role is granted for the incremental linkage tables, a cjk index and an index with several values per document. */
final class GrantsLinkageAndManyTest extends TestCase
{
    private static function names(): Names
    {
        return new Names();
    }

    /**
     * @param list<Grant> $grants
     *
     * @return list<string> "PRIVILEGES object" (with the columns) of every grant
     */
    private static function lines(array $grants): array
    {
        return array_map(static fn(Grant $g): string => implode(',', $g->privileges) . ' ' . $g->object . ($g->columns === [] ? '' : ' (' . implode(',', $g->columns) . ')') . ($g->optional ? ' optional' : ''), $grants);
    }

    private static function many(string $sync = 'queue', bool $returnable = true): IndexDefinition
    {
        $builder = IndexDefinition::builder('customers')->fromTable('customer')->field('name', 'A')
            ->field('city', 'C', many: ['from' => 'address', 'key' => 'customer_id', 'column' => 'city']);

        return ($returnable ? $builder->returnable('city') : $builder)->sync($sync)->build();
    }

    public function testTheIncrementalTablesAreGrantedPerRole(): void
    {
        $names = self::names();
        $grants = new Grants($names, false, linkage: true, dedupe: ['p'], incremental: ['p']);
        $membership = $names->linkageDedupe('p', 'membership_log');
        $rows = $names->linkageDedupe('p', 'rows');

        self::assertContains('SELECT ' . $membership, self::lines($grants->for(GrantRole::Search, [])));
        $worker = self::lines($grants->for(GrantRole::Worker, []));
        self::assertContains('SELECT,INSERT,DELETE ' . $rows, $worker);
        self::assertContains('UPDATE ' . $rows . ' (fp)', $worker);
        self::assertContains('SELECT,DELETE ' . $membership, $worker);
        self::assertSame([], array_values(array_filter(self::lines($grants->for(GrantRole::Admin, [])), static fn(string $l): bool => str_contains($l, 'membership_log'))));

        $owned = $grants->owned([]);
        foreach (['rows', 'rows_next', 'state', 'membership_log'] as $object) {
            self::assertContains($names->linkageDedupe('p', $object), $owned);
        }
        self::assertNotContains($rows, new Grants($names, false, linkage: false, dedupe: ['p'], incremental: ['p'])->owned([]), 'without linkage nothing of it is owned');
    }

    public function testTheGoldenRecordReadsTheChildTablesOfTheManyFieldsOfItsIndex(): void
    {
        $grants = new Grants(self::names(), false, linkage: true, dedupe: ['p'], golden: ['p' => 'customers']);

        $search = self::lines($grants->for(GrantRole::Search, [self::many(returnable: false)]));
        self::assertContains('SELECT "address" optional', $search);
        self::assertNotContains('SELECT "address" optional', self::lines(new Grants(self::names(), false)->for(GrantRole::Search, [self::many(returnable: false)])), 'without the golden profile nothing reads it');
    }

    public function testAnIndexWithACjkFieldGrantsTheCjkFunctionsToTheSearchRole(): void
    {
        $index = IndexDefinition::builder('notes')->fromTable('notes')->language('simple')->field('body', 'A', analyzer: 'cjk')->build();
        $names = self::names();
        $search = self::lines(new Grants($names, false)->for(GrantRole::Search, [$index]));

        self::assertContains('EXECUTE ' . $names->normFunction(true) . '(text)', $search);
        self::assertContains('EXECUTE ' . $names->cjkFoldFunction() . '(text)', $search);
        self::assertContains('EXECUTE ' . $names->cjkJamoFunction() . '(text)', $search);
        self::assertNotContains('EXECUTE ' . $names->cjkFoldFunction() . '(text)', self::lines(new Grants($names, false)->for(GrantRole::Search, [self::many()])));
    }

    public function testAReturnableManyFieldIsReadFromItsChildTableAndATriggerSyncWritesTheValues(): void
    {
        $names = self::names();
        $search = self::lines(new Grants($names, false)->for(GrantRole::Search, [self::many('trigger')]));

        self::assertContains('SELECT "address" optional', $search);
        self::assertContains('INSERT,DELETE ' . $names->values(self::many('trigger')), $search);
    }

    public function testAQueueIndexGrantsTheChildTableOfAReturnableManyFieldToo(): void
    {
        $search = self::lines(new Grants(self::names(), false)->for(GrantRole::Search, [self::many('queue')]));

        self::assertContains('SELECT "address" optional', $search);
    }
}
