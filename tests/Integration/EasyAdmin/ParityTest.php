<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\EasyAdmin;

use PHPUnit\Framework\Attributes\DataProvider;

/** Whatever is typed, the rows EasyAdmin finds are found: every text is searched without the bridge and with it. */
final class ParityTest extends AdminTestCase
{
    private const string ITEMS = '/admin/item';
    private const string ANY_WORD = '/admin/any-terms-item';

    #[\Override]
    protected static function prepare(): void
    {
        self::on()->console('fuzzphony:easyadmin', ['--apply' => true]);
    }

    /** @return iterable<string, array{0: string, 1: int, 2?: string}> typed text, number of rows, list */
    public static function lettersAndDigits(): iterable
    {
        yield 'a word' => ['mouse', 3];
        yield 'in capitals' => ['MOUSE', 3];
        yield 'twice' => ['mouse mouse', 3];
        yield 'the middle of a word' => ['ireles', 1];
        yield 'the end of a word' => ['board', 4];
        yield 'the middle of a word of an association' => ['ouse', 9];
        yield 'two words of one property' => ['wireless mouse', 1];
        yield 'words of several properties' => ['lamp lighting household', 2];
        yield 'words of to-many associations' => ['hands mouse bestseller', 1];
        yield 'a tab' => ["mouse\tpad", 1];
        yield 'a new line' => ["mouse\npad", 1];
        yield 'spaces around it' => ['  mouse  ', 3];
        yield 'a phrase' => ['"wired mouse"', 1];
        yield 'a phrase that is not closed' => ['"desk lamp', 1];
        yield 'a phrase and a word' => ['"garden furniture" 5001', 1];
        yield 'a phrase of one word' => ['"mouse"', 3];
        yield 'phrases of one word' => ['"mouse" "pad"', 1];
        yield 'a word of a long text' => ['battery', 1];
        yield 'the last word of a very long text' => ['lastword', 1];
        yield 'a word of 400 letters' => [AdminData::longWord(), 1];
        yield 'a part of a code' => ['3001', 2];
        yield 'an id and a price' => ['7', 9];
        yield 'zeros before an id and a price' => ['0007', 3];
        yield 'a price' => ['120', 2];
        yield 'a word and a number' => ['mouse 25', 1];
        yield 'an e-mail address' => ['alice.walker@example.com', 1, '/admin/login'];
        yield 'a part of e-mail addresses' => ['@example.com', 3, '/admin/login'];
        yield 'a number and a word' => ['1 mouse', 3];
        yield 'a number that is too large for an id' => ['99999999999999999999', 0];
        yield 'one letter' => ['a', 24];
        yield 'two letters' => ['la', 8];
        yield 'two letters in the middle of a word' => ['rd', 7];
        yield 'two letters twice' => ['oa rd', 4];
        yield 'two letters and a word' => ['tv stand', 1];
        yield 'Cyrillic letters' => ['ЛАМПА', 1];
        yield 'Japanese letters' => ['東京', 1];
        yield 'one Japanese letter' => ['京', 1];
        yield 'words of the query language' => ['mouse OR pad', 0];
        yield 'nothing' => ['zzzqqq', 0];
        yield 'nothing, 300 letters' => [str_repeat('x', 300), 0];
        yield 'nothing, 9,100 letters' => [str_repeat('nothing', 1300), 0];
        yield 'an empty text' => ['', 37];
        yield 'spaces' => ['   ', 37];
        yield 'thirty-two words' => [self::words(32, ' '), 1];
        yield 'more words than EasyAdmin 5 reads' => [self::words(40, ' '), 1];
        yield 'as many with commas' => [self::words(40, ','), 0];
        yield 'a phrase of as many' => ['"' . implode(' ', array_map(static fn(int $n): string => 'volume' . $n, range(1, 40))) . '"', 1];

        yield 'any word' => ['mouse lamp', 7, self::ANY_WORD];
        yield 'any word, one of them nowhere' => ['mouse zzzqqq', 3, self::ANY_WORD];
        yield 'any word, one of two letters' => ['mouse tv', 4, self::ANY_WORD];
        yield 'any word, one of them an id' => ['mouse 7', 12, self::ANY_WORD];
        yield 'any phrase' => ['"desk lamp" "wired mouse"', 2, self::ANY_WORD];

        yield 'a property that is never indexed' => ['hummingbird', 1, '/admin/family'];
        yield 'a secret of an association' => ['hummingbird', 1, '/admin/login'];
        yield 'an id that is a bigint' => ['1', 1, '/admin/login'];
        yield 'a code and a mistake' => ['keyboard', 0, '/admin/sku-item'];
        yield 'an id of a type EasyAdmin does not know' => ['7001', 0, '/admin/badge'];
    }

    /** Words the very long text contains. */
    private static function words(int $count, string $separator): string
    {
        return implode($separator, array_map(static fn(int $n): string => 'e' . $n, range(10, 9 + $count)));
    }

    #[DataProvider('lettersAndDigits')]
    public function testLettersAndDigitsFindExactlyTheRowsOfEasyAdmin(string $typed, int $count, string $list = self::ITEMS): void
    {
        $own = self::off()->search($list, $typed);
        $found = $this->found($list, $typed);

        self::assertCount($count, $own->ids);
        self::assertEqualsCanonicalizing($own->ids, $found->ids);
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2?: string}> typed text, the rows that contain its words, list */
    public static function accentsAndSigns(): iterable
    {
        $mice = ['Mouse pad', 'Wired mouse', 'Wireless mouse'];
        yield 'an accent' => ['café', ['Café table']];
        yield 'an accent, in capitals' => ['CAFÉ', ['Café table']];
        yield 'no accent, the row has one' => ['cafe', ['Café table']];
        yield 'an accent, the row has none' => ['mousé', $mice];
        yield 'several accents' => ['creme brulee', ['Crème brûlée torch']];
        yield 'a letter that stands for two' => ['strasse', ['Straßenschild']];
        yield 'a ligature' => ['aether', ['Æther speaker']];
        yield 'a typographic ligature' => ['fine', ["\u{FB01}ne liner"]];
        yield 'a Greek accent' => ['φωτιστικο', ['Επιτραπέζιο φωτιστικό']];
        yield 'an accent in an embedded object' => ['gyor', ['North depot'], '/admin/depot'];

        yield 'a code' => ['KB-3001', ['Mechanical keyboard']];
        yield 'a code without its sign' => ['kb3001', ['Mechanical keyboard']];
        yield 'a code with a space' => ['kb 3001', ['Mechanical keyboard']];
        yield 'an apostrophe' => ["o'brien", ["O'Brien chair"]];
        yield 'brackets' => ['(left)', ['Sofa (left) bed']];
        yield 'a tag' => ['<b>bold</b>', ['<b>Bold</b> label']];
        yield 'an exclamation mark' => ['wow!', ['Wow! sticker']];
        yield 'an underscore' => ['snake_case', ['snake_case mug']];
        yield 'a backslash' => ['back\\slash', ['Back\\slash poster']];
        yield 'a percent sign' => ['100%', ['100% cotton towel', 'Wired mouse', 'Wireless mouse', 'Adapter cable', 'Encyclopedia']];
        yield 'signs of the query language' => ['-mouse', $mice];
        yield 'a star' => ['mouse*', $mice];
        yield 'a word in brackets' => ['(mouse)', $mice];
        yield 'words with a sign between them' => ['mouse|pad', ['Mouse pad']];
        yield 'words around a sign' => ['mouse & pad', ['Mouse pad']];
        yield 'a quote inside' => ['mouse"pad', ['Mouse pad']];
        yield 'a field of the query language' => ['productName:mouse', []];
        yield 'an e-mail address' => ['walter@example.com', []];
        yield 'a list of words in one property' => ['milk,bread', ['Shopping list'], '/admin/memo'];

        foreach (['%', '_', '!', '\\', '-', '---', '...', '%%%', '___', '((( ', '&', "\u{1F642}", '""', "\0", "\xff"] as $signs) {
            yield 'only signs: ' . bin2hex($signs) => [$signs, []];
        }
        foreach (['ms-10', 'c++', '<b>', '-1', '1.5'] as $short) {
            yield 'short words and signs: ' . $short => [$short, []];
        }
        // EasyAdmin 5 reads the number; EasyAdmin 4 finds nothing, so the rows with a word that begins with 7 are the next best
        yield 'a number with a sign' => ['+7', self::easyAdmin4() ? ['Size 7 boots', 'Straßenschild', 'Æther speaker', "\u{FB01}ne liner"] : []];
        foreach (['cot%wel', 'a_c'] as $wildcard) {
            yield 'a wildcard of EasyAdmin 4: ' . $wildcard => [$wildcard, []];
        }

        yield 'a UUID that is an id' => [AdminData::BESTSELLER, [], '/admin/tag'];
        yield 'a UUID that is an id object' => [AdminData::CRATE, [], '/admin/crate'];
        yield 'a UUID that is no id' => [AdminData::PARCEL_REFERENCE, [], '/admin/parcel'];
        yield 'a ULID' => [AdminData::PARCEL, [], '/admin/parcel'];
        yield 'a code that is an id' => ['SUMMER-25', ['Summer sale', 'Two for one'], '/admin/voucher'];
    }

    /** @param list<string> $rows */
    #[DataProvider('accentsAndSigns')]
    public function testAccentsAndSignsMakeNoDifference(string $typed, array $rows, string $list = self::ITEMS): void
    {
        $own = self::off()->search($list, $typed);
        $found = $this->found($list, $typed);

        self::assertEqualsCanonicalizing(array_values(array_unique([...$own->rows, ...$rows])), $found->rows);
    }

    /** The page of the bridge, and the proof that its index has answered. */
    private function found(string $list, string $typed): Listing
    {
        self::on()->log()->lines = [];
        $found = self::on()->search($list, $typed);
        self::assertSame(200, $found->status);
        self::assertSame(count($found->ids), $found->total);
        self::assertSame([], preg_grep('/^(debug|info|notice)/', self::on()->log()->lines, PREG_GREP_INVERT));

        return $found;
    }
}
