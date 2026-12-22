<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Locale\Gazetteer;
use PHPUnit\Framework\TestCase;

/** Pins the exact messages, counts and merge semantics of the gazetteer builder. */
final class GazetteerMutationTest extends TestCase
{
    /** @param list<array<string, mixed>> $rows */
    private static function failure(array $rows): InvalidDefinition
    {
        try {
            Gazetteer::fromRows($rows, 'places.csv');
        } catch (InvalidDefinition $e) {
            return $e;
        }
        self::fail('no InvalidDefinition');
    }

    public function testAnEmptyGazetteerHasNoRows(): void
    {
        self::assertSame(0, new Gazetteer()->rows);
    }

    public function testEveryBadRowIsReportedWithItsOneBasedNumberAndTheIndexNamesTheOrigin(): void
    {
        $e = self::failure([
            ['id' => 'a', 'name' => ''],
            ['id' => 'b', 'name' => 'Bee', 'kind' => 'nonsense'],
            ['id' => 'c', 'name' => 'Cee', 'kind' => 'alias', 'valid_to' => 'x2024'],
            ['id' => 'd', 'name' => 'Dee', 'kind' => 'alias', 'valid_to' => '20245'],
            ['id' => 'e', 'name' => 'Eee', 'kind' => 'alias', 'valid_to' => '2024'],
        ]);

        self::assertSame('gazetteer places.csv', $e->index);
        self::assertSame([
            'row 1: id and name are required',
            'row 2: kind "nonsense" is not one of canonical, alias, historical, district',
            'row 3: valid_to "x2024" is not a year',
            'row 4: valid_to "20245" is not a year',
        ], $e->violations);
    }

    public function testAtMostTwentyProblemsAreListedTheFirstOnesFirst(): void
    {
        $rows = [];
        for ($i = 0; $i < 25; ++$i) {
            $rows[] = ['id' => 'x' . $i, 'name' => ''];
        }

        $violations = self::failure($rows)->violations;

        self::assertCount(20, $violations);
        self::assertSame('row 1: id and name are required', $violations[0]);
        self::assertSame('row 20: id and name are required', $violations[19]);
    }

    public function testTwoParentsForOneIdIsAProblem(): void
    {
        $e = self::failure([
            ['id' => 'a', 'name' => 'Aaa', 'kind' => 'canonical', 'parent' => 'p'],
            ['id' => 'a', 'name' => 'Aaa two', 'kind' => 'alias', 'parent' => 'q'],
        ]);

        self::assertSame(['row 2: id "a" has two different parents'], $e->violations);
    }

    public function testAHierarchyCycleNamesTheIdWhereTheWalkClosesIt(): void
    {
        $rows = [
            ['id' => 'a', 'name' => 'Aaa', 'kind' => 'canonical', 'parent' => 'b'],
            ['id' => 'b', 'name' => 'Bbb', 'kind' => 'canonical', 'parent' => 'a'],
        ];

        $e = self::failure($rows);

        self::assertSame('gazetteer places.csv', $e->index);
        self::assertSame(['the hierarchy has a cycle through "a"'], $e->violations);
    }

    public function testASelfParentIsACycle(): void
    {
        $e = self::failure([['id' => 'a', 'name' => 'Aaa', 'kind' => 'canonical', 'parent' => 'a']]);

        self::assertSame(['the hierarchy has a cycle through "a"'], $e->violations);
    }

    public function testTheDisplayNameIsTheCanonicalOneThenTheDistrictWhateverTheRowOrder(): void
    {
        $g = Gazetteer::fromRows([
            ['id' => '1', 'name' => 'Aaa district', 'kind' => 'district'],
            ['id' => '1', 'name' => 'Zzz canonical', 'kind' => 'canonical'],
            ['id' => '1', 'name' => 'Bbb alias', 'kind' => 'alias'],
            ['id' => '2', 'name' => 'Aaa alias', 'kind' => 'alias'],
            ['id' => '2', 'name' => 'Zzz district', 'kind' => 'district'],
            ['id' => '3', 'name' => 'Qqq historical', 'kind' => 'historical'],
            ['id' => '3', 'name' => 'Ppp alias', 'kind' => 'alias'],
        ], 'x');

        self::assertSame('zzz canonical', $g->label('1'));
        self::assertSame('zzz district', $g->label('2'));
        self::assertSame('ppp alias', $g->label('3'), 'the smallest name breaks a tie');
        self::assertSame('unknown', $g->label('unknown'));
    }

    public function testValuesAreTrimmedAndAnIntegerIdIsAccepted(): void
    {
        $g = Gazetteer::fromRows([
            ['id' => ' a ', 'name' => ' Aaa ', 'kind' => ' canonical ', 'parent' => ' 7 ', 'valid_to' => ' 1999 '],
            ['id' => 7, 'name' => 'Seven', 'kind' => 'canonical'],
        ], 'x');

        self::assertSame('a', $g->canonical('aaa'));
        self::assertSame('7', $g->canonical('seven'));
        self::assertSame(['7'], $g->ancestors('a'));
        self::assertSame(2, $g->rows);
    }

    public function testAnAmbiguousNameIsDroppedAndWarnedWithTheIds(): void
    {
        $g = Gazetteer::fromRows([
            ['id' => 'one', 'name' => 'Same', 'kind' => 'canonical'],
            ['id' => 'two', 'name' => 'Same', 'kind' => 'alias'],
            ['id' => 'two', 'name' => 'Other', 'kind' => 'canonical', 'parent' => 'ghost'],
        ], 'x');

        self::assertNull($g->canonical('same'));
        self::assertSame('two', $g->canonical('other'));
        self::assertSame(['ambiguous name "same" (one, two): dropped', 'orphan parent "ghost" of "two": ignored'], $g->warnings);
        self::assertSame([], $g->ancestors('two'));
        self::assertSame(1, $g->names());
    }

    public function testTheAncestorWalkIsBoundedForAHandBuiltCycle(): void
    {
        $g = new Gazetteer([], [], ['a' => 'b', 'b' => 'a']);

        self::assertCount(16, $g->ancestors('a'));
    }

    public function testTheFingerprintIsSixteenCharsAndIndependentOfTheRowOrder(): void
    {
        $rows = [
            ['id' => 'b', 'name' => 'Bbb', 'kind' => 'canonical', 'parent' => 'z'],
            ['id' => 'a', 'name' => 'Aaa', 'kind' => 'canonical', 'parent' => 'z'],
            ['id' => 'z', 'name' => 'Zzz', 'kind' => 'canonical'],
        ];
        $first = Gazetteer::fromRows($rows, 'x');
        $second = Gazetteer::fromRows(array_reverse($rows), 'x');

        self::assertSame(16, strlen($first->fingerprint()));
        self::assertSame(substr(hash('sha256', serialize([['aaa' => 'a'], ['a' => 'aaa'], []])), 0, 16), Gazetteer::fromRows([$rows[1]], 'x')->fingerprint());
        self::assertSame($first->fingerprint(), $second->fingerprint());
        self::assertNotSame($first->fingerprint(), Gazetteer::fromRows([$rows[0]], 'x')->fingerprint());
    }

    public function testTheFingerprintDoesNotDependOnTheOrderOfParentsEither(): void
    {
        $rows = [
            ['id' => 'z', 'name' => 'Zzz', 'kind' => 'canonical'],
            ['id' => 'y', 'name' => 'Yyy', 'kind' => 'canonical'],
            ['id' => 'a', 'name' => 'Aaa', 'kind' => 'canonical', 'parent' => 'z'],
            ['id' => 'b', 'name' => 'Bbb', 'kind' => 'canonical', 'parent' => 'y'],
        ];
        $other = [$rows[1], $rows[0], $rows[3], $rows[2]];

        self::assertSame(Gazetteer::fromRows($rows, 'x')->fingerprint(), Gazetteer::fromRows($other, 'x')->fingerprint());
    }

    /** @param list<array<string, mixed>> $rows */
    private static function g(array $rows): Gazetteer
    {
        return Gazetteer::fromRows($rows, 'x');
    }

    public function testMergeKeepsTheFirstLabelAndParentsAndSumsTheRows(): void
    {
        $first = self::g([
            ['id' => '1', 'name' => 'First one', 'kind' => 'canonical', 'parent' => '9'],
            ['id' => '3', 'name' => 'Third', 'kind' => 'canonical'],
            ['id' => '9', 'name' => 'Nine', 'kind' => 'canonical'],
        ]);
        $second = self::g([
            ['id' => '1', 'name' => 'Second one', 'kind' => 'canonical', 'parent' => '8'],
            ['id' => '2', 'name' => 'Two', 'kind' => 'canonical', 'parent' => '8'],
            ['id' => '8', 'name' => 'Eight', 'kind' => 'canonical'],
        ]);
        $third = self::g([['id' => '4', 'name' => 'Four', 'kind' => 'canonical']]);

        $merged = Gazetteer::merge($first, $second, $third);

        self::assertSame(7, $merged->rows);
        self::assertSame('first one', $merged->label('1'));
        self::assertSame('third', $merged->label('3'), 'the first file labels survive');
        self::assertSame('two', $merged->label('2'));
        self::assertSame('four', $merged->label('4'));
        self::assertSame(['9'], $merged->ancestors('1'), 'the first parent is kept');
        self::assertSame(['8'], $merged->ancestors('2'), 'the parents after a conflicting one are merged too');
        self::assertSame(['id "1" has the parent "9" in one file and "8" in another: the first is kept'], array_values(array_filter($merged->warnings, static fn(string $w): bool => str_starts_with($w, 'id '))));
    }

    public function testMergeKeepsTheWarningsOfEveryFile(): void
    {
        $first = self::g([['id' => '1', 'name' => 'Aaa', 'kind' => 'canonical', 'parent' => 'ghost1']]);
        $second = self::g([['id' => '2', 'name' => 'Bbb', 'kind' => 'canonical', 'parent' => 'ghost2']]);

        self::assertSame(
            ['orphan parent "ghost1" of "1": ignored', 'orphan parent "ghost2" of "2": ignored'],
            Gazetteer::merge($first, $second)->warnings,
        );
    }

    public function testMergeDropsANameTwoFilesGiveToDifferentIdsAndKeepsTheOthers(): void
    {
        $first = self::g([['id' => '1', 'name' => 'Clash', 'kind' => 'canonical']]);
        $second = self::g([['id' => '2', 'name' => 'Clash', 'kind' => 'alias'], ['id' => '2', 'name' => 'After clash', 'kind' => 'canonical']]);
        $third = self::g([['id' => '3', 'name' => 'Clash', 'kind' => 'alias'], ['id' => '3', 'name' => 'After third', 'kind' => 'canonical']]);

        $merged = Gazetteer::merge($first, $second, $third);

        self::assertNull($merged->canonical('clash'), 'a name dropped once stays dropped for the later files');
        self::assertSame('2', $merged->canonical('after clash'));
        self::assertSame('3', $merged->canonical('after third'));
        self::assertSame(['ambiguous name "clash" (1, 2) across files: dropped'], $merged->warnings);
    }

    public function testMergeIgnoresTheLinksOfACycleOnlyTheCombinationMakes(): void
    {
        $first = self::g([
            ['id' => 'c', 'name' => 'Ccc', 'kind' => 'canonical', 'parent' => 'a'],
            ['id' => 'a', 'name' => 'Aaa', 'kind' => 'canonical', 'parent' => 'b'],
            ['id' => 'b', 'name' => 'Bbb', 'kind' => 'canonical'],
        ]);
        $second = self::g([
            ['id' => 'b', 'name' => 'Bbb', 'kind' => 'canonical', 'parent' => 'a'],
            ['id' => 'a', 'name' => 'Aaa', 'kind' => 'canonical'],
        ]);

        $merged = Gazetteer::merge($first, $second);

        self::assertSame(['the hierarchy has a cycle through "a" across files: the links of the cycle are ignored'], $merged->warnings);
        self::assertSame([], $merged->ancestors('a'));
        self::assertSame([], $merged->ancestors('b'));
        self::assertSame([], $merged->ancestors('c'), 'the walk that found the cycle gives up all its links');
    }
}
