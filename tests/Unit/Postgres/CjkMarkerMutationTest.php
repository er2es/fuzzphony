<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Postgres;

use Fuzzphony\Engine\Postgres\CjkMarker;
use Fuzzphony\Engine\Postgres\Highlighter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The exact marks of the cjk highlighter: word boundaries, overlapping matches, protected markup, the excerpt window. */
final class CjkMarkerMutationTest extends TestCase
{
    /**
     * @param list<string> $lexemes
     *
     * @return string the marks shown as [ and ]
     */
    private static function marked(string $text, array $lexemes, bool $whole = true): string
    {
        return str_replace([Highlighter::START, Highlighter::STOP], ['[', ']'], CjkMarker::mark($text, $lexemes, $whole));
    }

    public function testTheLexemesAreUniqueAndReindexed(): void
    {
        self::assertSame(['a', 'b'], CjkMarker::lexemes("'a' & 'a' & 'b'"));
    }

    public function testNegatedLexemesAreLeftOutAtAnyDepth(): void
    {
        self::assertSame(['a', 'd', 'g'], CjkMarker::lexemes("'a' & !'c' & ('d' | 'a') & !('e' & ('f')) & 'g'"));
        self::assertSame(['東京', 'x'], CjkMarker::lexemes("'東京':* & 'x'"));
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function marks(): iterable
    {
        yield 'a multibyte capital is folded per character' => ['École', ['école'], '[École]'];
        yield 'overlapping matches are all found' => ['東東東', ['東東'], '[東東東]'];
        yield 'overlapping matches one byte apart are all found' => ['---', ['--'], '[---]'];
        yield 'a word after a space is marked' => ['a tokyo', ['tokyo'], 'a [tokyo]'];
        yield 'a word never starts in the middle of a word' => ['xtokyo tokyo', ['tokyo'], 'xtokyo [tokyo]'];
        yield 'an accented letter is a letter too' => ['éabc abc', ['abc'], 'éabc [abc]'];
        yield 'a CJK character before a word is no word letter' => ['x東abc', ['abc'], 'x東[abc]'];
        yield 'a CJK run is marked inside a word' => ['abc東京', ['東京'], 'abc[東京]'];
        yield 'an empty lexeme marks nothing' => ['東京', [''], '東京'];
        yield 'markup is never marked' => ['<東京>東京', ['東京'], '<東京>[東京]'];
        yield 'markup and entities together' => ['<東京>東京 &amp;', ['東京'], '<東京>[東京] &amp;'];
        yield 'an entity is never marked' => ['amp &amp;', ['amp'], '[amp] &amp;'];
        yield 'full width letters fold' => ['Ａｂｃ 東京', ['abc'], '[Ａｂｃ] 東京'];
    }

    /** @param list<string> $lexemes */
    #[DataProvider('marks')]
    public function testTheMarks(string $text, array $lexemes, string $expected): void
    {
        self::assertSame($expected, self::marked($text, $lexemes));
    }

    public function testAWholeTextOfExactlyTwoHundredCharactersIsNotCut(): void
    {
        $text = str_repeat('あ', 200);

        self::assertSame($text, self::marked($text, ['東京']));
        self::assertSame(str_repeat('あ', 90) . ' …', self::marked(str_repeat('あ', 201), ['東京']));
    }

    public function testAnExcerptShowsTheContextAroundTheFirstMark(): void
    {
        $text = str_repeat('あ', 100) . '東京' . str_repeat('い', 200);

        self::assertSame('… ' . str_repeat('あ', 30) . '[東京]' . str_repeat('い', 88) . ' …', self::marked($text, ['東京'], false));
    }
}
