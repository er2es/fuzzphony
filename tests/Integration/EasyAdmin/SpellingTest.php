<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** What a mistyped text finds, and in what order the rows are listed. */
final class SpellingTest extends AdminTestCase
{
    private const string ITEMS = '/admin/item';
    private const array KEYBOARDS = ['Adapter cable', 'Compact keyboard', 'Keyboard', 'Mechanical keyboard'];

    #[\Override]
    protected static function prepare(): void
    {
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function mistypedTexts(): iterable
    {
        $mice = ['Mouse pad', 'Wired mouse', 'Wireless mouse'];
        yield 'a missing letter: Hughes, not Hugo' => ['/admin/customer', 'huges', ['Walter Hughes']];
        yield 'a letter too many' => [self::ITEMS, 'keybooard', self::KEYBOARDS];
        yield 'two letters swapped' => [self::ITEMS, 'keybaord', self::KEYBOARDS];
        yield 'a wrong letter' => [self::ITEMS, 'enciclopedia', ['Encyclopedia']];
        yield 'two mistakes in a long word' => [self::ITEMS, 'enzyklopedia', ['Encyclopedia']];
        yield 'one word of two' => ['/admin/party', 'wagnr katalin', ['Katalin Wagner']];
        yield 'both words' => [self::ITEMS, 'wirelss mosue', ['Wireless mouse']];
        yield 'the closest of two similar words' => [self::ITEMS, 'wirelss mouse', ['Wireless mouse']];
        yield 'a short word that is right and one that is not' => [self::ITEMS, 'tv stnad', ['TV stand']];
        yield 'a digit and a word that is not right' => [self::ITEMS, '1 mosue', $mice];
        yield 'accents left out too' => [self::ITEMS, 'creme brulle', ['Crème brûlée torch']];
        yield 'Cyrillic letters' => [self::ITEMS, 'настолная', ['Настольная лампа']];
        yield 'an e-mail address' => ['/admin/login', 'alice.wlaker@example.com', ['Alice Walker']];
        yield 'an e-mail address nobody has' => ['/admin/login', 'nobody@example.com', []];
        yield 'a phrase nobody has written' => [self::ITEMS, '"desk mouse"', []];
        yield 'the words of a row, but not as a phrase' => [self::ITEMS, '"mouse wired"', []];
        yield 'one word anywhere is enough' => ['/admin/any-terms-item', 'mosue zzzqqq', $mice];
        yield 'any of two mistyped words' => ['/admin/any-terms-item', 'mosue enciclopedia', [...$mice, 'Encyclopedia']];
        yield 'a word that is nowhere, beside a right one' => [self::ITEMS, 'mouse zzzqqq', []];
        yield 'words of two rows' => [self::ITEMS, 'wired keyboard', []];
        yield 'three letters' => [self::ITEMS, 'mgu', []];
        yield 'a word with a digit' => [self::ITEMS, 'playstaton5', []];
        yield 'a code: one digit off is another code' => [self::ITEMS, 'KB-3009', []];
        yield 'a long text' => [self::ITEMS, 'batery', []];
        yield 'a list of words in one property' => ['/admin/memo', 'mlik', []];
    }

    /** @param list<string> $rows */
    #[DataProvider('mistypedTexts')]
    public function testAMistypedTextFindsTheClosestSpelling(string $list, string $typed, array $rows): void
    {
        self::assertSame(0, self::off()->search($list, $typed)->total);
        $found = self::on()->search($list, $typed);
        self::assertEqualsCanonicalizing($rows, $found->rows);
        self::assertSame(count($rows), $found->total);
    }

    /** Which texts of an association a Doctrine filter hides is not in the index: EasyAdmin searches them itself, as they are typed. */
    public function testTheTextOfAFilteredAssociationIsFoundAsItIs(): void
    {
        self::assertSame(['Desk lamp', 'Floor lamp'], self::on()->search(self::ITEMS, 'lighting', ['app' => 'not_deleted'])->rows);
        self::assertSame([], self::on()->search(self::ITEMS, 'ligthing', ['app' => 'not_deleted'])->rows);
    }

    /**
     * `hugo` is close to `huges`, and `wired` to `wireless`: a user who typed it right does not want the others.
     *
     * @param list<string> $rows
     */
    #[TestWith(['/admin/customer', 'hugo', ['Hugo Walters']])]
    #[TestWith(['/admin/customer', 'hughes', ['Walter Hughes']])]
    #[TestWith([self::ITEMS, 'wired', ['Wired mouse']])]
    #[TestWith([self::ITEMS, 'KB-3003', ['Keyboard']])]
    public function testNoLookalikesWhenARowContainsTheText(string $list, string $typed, array $rows): void
    {
        self::assertSame($rows, self::on()->search($list, $typed)->rows);
    }

    /** @return iterable<string, array{string, string, string}> list, typed text, the first row */
    public static function bestRows(): iterable
    {
        yield 'the whole name' => [self::ITEMS, 'keyboard', 'Keyboard'];
        yield 'the whole name, mistyped' => [self::ITEMS, 'keybaord', 'Keyboard'];
        yield 'the beginning of the name' => ['/admin/party', 'hughes', 'Hughes Metal Works'];
        yield 'an id' => [self::ITEMS, '37', 'Keyboard'];
        yield 'an id of one digit' => [self::ITEMS, '7', 'Desk lamp'];
        yield 'an id that begins another one' => ['/admin/voucher', 'SUMMER-25', 'Summer sale'];
        yield 'the one row with the typed signs' => [self::ITEMS, 'c++', 'C++ primer'];
    }

    #[DataProvider('bestRows')]
    public function testTheBestRowComesFirst(string $list, string $typed, string $first): void
    {
        self::assertSame($first, self::on()->search($list, $typed)->rows[0] ?? null);
    }

    #[TestWith(['keyboard'])]
    #[TestWith(['keybaord'])]
    public function testAMatchInTheNameComesBeforeOneInALongText(string $typed): void
    {
        self::assertSame('Adapter cable', self::on()->search(self::ITEMS, $typed)->rows[3]);
    }

    /**
     * The archived items are listed newest first, the items by their name.
     *
     * @param list<string> $ids
     */
    #[TestWith(['/admin/archived-item', 'brass', ['4', '3', '1']])]
    #[TestWith(['/admin/archived-item', 'brsas', ['4', '3', '1']])]
    #[TestWith([self::ITEMS, 'computers', ['6', '5', '4', '3', '2', '1']])]
    public function testRowsThatAreEquallyGoodKeepTheOrderOfTheList(string $list, string $typed, array $ids): void
    {
        self::assertSame($ids, self::on()->search($list, $typed)->ids);
    }
}
