<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage\Review;

use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\RecordLinkage\Review\BulkCriteria;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BulkCriteriaTest extends TestCase
{
    public function testParsesEveryRelation(): void
    {
        $c = BulkCriteria::parse(['>=0.97', ' < 0.6', '=1', '!=0.5', '<=.5', '>0', 'between:0.9, 0.99'], ['tax_id:equal', 'name:different', 'birth_date:both-present']);
        self::assertSame([['>=', [0.97]], ['<', [0.6]], ['=', [1.0]], ['<>', [0.5]], ['<=', [0.5]], ['>', [0.0]], ['between', [0.9, 0.99]]], $c->probability);
        self::assertSame([['tax_id', 'equal'], ['name', 'different'], ['birth_date', 'both-present']], $c->fields);
        $c->assertBounded();
        self::assertSame($c->canonical(), BulkCriteria::parse(['>=0.97', '<0.6', '=1', '!=0.5', '<=.5', '>0', 'between:0.9,0.99'], ['tax_id:equal', 'name:different', 'birth_date:both-present'])->canonical());
    }

    public function testACallWithoutAProbabilityBoundIsRefusedWithAHelpfulMessage(): void
    {
        $c = BulkCriteria::parse([], ['tax_id:equal']);
        try {
            $c->assertBounded();
            self::fail('refused');
        } catch (InvalidQuery $e) {
            self::assertSame('decide-where needs a probability bound, e.g. --p=">=0.97" (review pairs only; see docs/linkage.md#bulk-decisions)', $e->getMessage());
        }
    }

    /**
     * @param list<string> $p
     * @param list<string> $f
     */
    #[DataProvider('bad')]
    public function testRefusesWhatItDoesNotUnderstand(array $p, array $f): void
    {
        $this->expectException(InvalidQuery::class);
        BulkCriteria::parse($p, $f);
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function bad(): iterable
    {
        yield 'no operator' => [['0.97'], []];
        yield 'above one' => [['>1.5'], []];
        yield 'negative' => [['>-0.1'], []];
        yield 'sql' => [['>=0.9 OR 1=1'], []];
        yield 'between reversed' => [['between:0.9,0.5'], []];
        yield 'between above one' => [['between:0.5,2'], []];
        yield 'between one bound' => [['between:0.5'], []];
        yield 'relation' => [['>=0.9'], ['tax_id:like']];
        yield 'no relation' => [['>=0.9'], ['tax_id']];
        yield 'no field' => [['>=0.9'], [':equal']];
    }

    /**
     * @param list<mixed> $p
     * @param list<mixed> $f
     */
    #[DataProvider('badConstructed')]
    public function testTheConstructorRefusesWhatWouldReachSql(array $p, array $f): void
    {
        $this->expectException(InvalidQuery::class);
        (new \ReflectionClass(BulkCriteria::class))->newInstanceArgs([$p, $f]); // untyped input, as an API caller may give it
    }

    /** @return iterable<string, array{list<mixed>, list<mixed>}> */
    public static function badConstructed(): iterable
    {
        yield 'injected operator' => [[[">= 0 AND EXISTS (SELECT 1 FROM x) AND 0 <=", [0.0]]], []];
        yield 'or breakout' => [[["IS NOT NULL OR r.tenant <> '' OR 0 =", [0.0]]], []];
        yield 'unknown operator' => [[['LIKE', [0.5]]], []];
        yield 'no bound' => [[['>=', []]], []];
        yield 'two bounds for one' => [[['>=', [0.1, 0.2]]], []];
        yield 'one bound for between' => [[['between', [0.1]]], []];
        yield 'above one' => [[['>=', [1.5]]], []];
        yield 'negative' => [[['>=', [-0.1]]], []];
        yield 'nan' => [[['>=', [NAN]]], []];
        yield 'string bound' => [[['>=', ['0 OR 1=1']]], []];
        yield 'between reversed' => [[['between', [0.9, 0.5]]], []];
        yield 'unknown relation' => [[['>=', [0.5]]], [['tax_id', 'nonsense']]];
        yield 'empty field' => [[['>=', [0.5]]], [['', 'equal']]];
        yield 'malformed field' => [[['>=', [0.5]]], ['tax_id:equal']];
    }

    public function testAValidConstructedCriteriaIsAccepted(): void
    {
        $c = new BulkCriteria([['>=', [0.9]], ['between', [0.1, 0.5]]], [['tax_id', 'equal']]);
        self::assertCount(2, $c->probability);
    }
}
