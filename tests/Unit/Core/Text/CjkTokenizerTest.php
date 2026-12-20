<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Core\Text;

use Fuzzphony\Core\Definition\Analyzer;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Query\Ast\Node;
use Fuzzphony\Core\Query\QueryParser;
use Fuzzphony\Core\Text\CjkTokenizer;
use Fuzzphony\Engine\Postgres\CjkMarker;
use Fuzzphony\Engine\Postgres\Highlighter;
use Fuzzphony\Engine\Postgres\Schema\PostgresSchemaGenerator;
use Fuzzphony\Engine\Postgres\Sql\TsQueryCompiler;
use Fuzzphony\RecordLinkage\Definition\Comparator;
use PHPUnit\Framework\TestCase;

final class CjkTokenizerTest extends TestCase
{
    public function testTheFoldMakesWidthAndKanaVariantsEqual(): void
    {
        self::assertSame('リンゴ', CjkTokenizer::fold('りんご'));
        self::assertSame('ABC123 カタカナ', CjkTokenizer::fold('ＡＢＣ１２３ ｶﾀｶﾅ'));
        self::assertSame('キログラム', CjkTokenizer::fold('㌔グラム'));
        self::assertSame('ヽヾ', CjkTokenizer::fold('ゝゞ'));
    }

    public function testIndexTextIsBigramsAndTheLastCharacter(): void
    {
        self::assertSame(' 東京 京タ タワ ワー ー ', CjkTokenizer::indexText('東京タワー'));
        self::assertSame(' 猫 ', CjkTokenizer::indexText('猫'));
        self::assertSame('Tokyo  東京 京 ', CjkTokenizer::indexText('Tokyo 東京'));
        self::assertSame(' 山田 田太 太郎 郎 ', CjkTokenizer::indexText('山田 太郎'), 'a space between Han characters is dropped');
        self::assertSame(' 서울 울에 에   가다 다 ', CjkTokenizer::indexText('서울에 가다'), 'Hangul keeps its spaces');
    }

    public function testQueryTokens(): void
    {
        self::assertSame([['東京', false, 1], ['京タ', false, 1], ['タワ', false, 1], ['ワー', false, 2]], CjkTokenizer::queryTokens('東京タワー'));
        self::assertSame([['猫', true, 1]], CjkTokenizer::queryTokens('猫'));
        self::assertSame([['tokyo', false, 1], ['東京', false, 2]], CjkTokenizer::queryTokens('Tokyo東京'));
        self::assertSame([], CjkTokenizer::queryTokens('、。'));
    }

    public function testTheTsqueryOfACjkIndex(): void
    {
        $index = IndexDefinition::builder('x')->fromTable('t')->field('title', 'A', analyzer: 'cjk')->language('simple')->build();
        $compiler = new TsQueryCompiler($index);
        $parse = static fn(string $q): Node => new QueryParser()->parse($q)->root ?? throw new \LogicException('empty query');
        self::assertSame("('東京' <-> '京タ' <-> 'タワ' <-> 'ワー')", $compiler->compile($parse('"東京 タワー"')), 'a space between Han / kana characters is no gap');
        self::assertSame("('tokyo' <-> '東京')", $compiler->compile($parse('Tokyo東京')));
        self::assertSame("('東京' <2> 'tower')", $compiler->compile($parse('東京tower')), 'the last character of a run is stored behind its last bigram');
        self::assertSame("'猫':*", $compiler->compile($parse('猫')));
        self::assertSame("('東京' <-> '京都')", $compiler->compile($parse('東京都')));
        self::assertTrue($compiler->hasSequence($parse('東京都')));
        self::assertFalse($compiler->hasSequence($parse('猫')));
    }

    public function testAnUnscopedWordAlsoLooksInThePlainFields(): void
    {
        $index = IndexDefinition::builder('x')->fromTable('t')->field('title', 'A', analyzer: 'cjk')->field('plain', 'B')->language('simple')->build();
        $compiler = new TsQueryCompiler($index);
        $parse = static fn(string $q): Node => new QueryParser()->parse($q)->root ?? throw new \LogicException('empty query');
        self::assertSame("(('東京' <-> '京タ' <-> 'タワ' <-> 'ワー') | '東京タワー')", $compiler->compile($parse('東京タワー')));
        self::assertSame("'tokyo'", $compiler->compile($parse('Tokyo')), 'a Latin word is the same in both forms');
        self::assertSame("'plain':B", $compiler->compile($parse('plain:plain')) ?? '');
        self::assertSame("'東京タワー':B", $compiler->compile($parse('plain:東京タワー')), 'a scoped word keeps its field analyzer');
    }

    public function testTheAnalyzerNeedsTheSimpleLanguage(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('needs the text language "simple"');
        IndexDefinition::builder('x')->fromTable('t')->field('title', 'A', analyzer: 'cjk')->language('english')->build();
    }

    public function testCjkAndCjkZhCannotBeMixed(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('cannot be mixed');
        IndexDefinition::builder('x')->fromTable('t')->field('title', 'A', analyzer: 'cjk')->field('zh', 'B', analyzer: 'cjk_zh')->language('simple')->build();
    }

    public function testMarkerMarksLatinWordsNotSubstringsAndNeverInsideTags(): void
    {
        $s = Highlighter::START;
        $e = Highlighter::STOP;
        self::assertSame($s . 'Pan' . $e . 'asonic Japan ' . $s . 'パナ' . $e . 'ソニック', CjkMarker::mark('Panasonic Japan パナソニック', ['pan', 'パナ'], true));
        self::assertSame('<b>' . $s . '東京' . $e . '</b>', CjkMarker::mark('<b>東京</b>', ['b', '東京'], true));
        self::assertSame('a &amp; b', CjkMarker::mark('a &amp; b', ['amp'], true));
        self::assertSame('tower' . $s . '東京' . $e, CjkMarker::mark('tower東京', ['東京'], true));
        self::assertSame($s . 'tower' . $e . '東京', CjkMarker::mark('tower東京', ['tower'], true));
    }

    public function testTheMarkerSkipsANegatedGroupAndKeepsWhatComesAfterIt(): void
    {
        self::assertSame(['猫'], CjkMarker::lexemes("!('東京' | ('大阪' & '京都')) & '猫'"));
        self::assertSame(['a', 'c'], CjkMarker::lexemes("'a' & (!('b') & 'c')"));
    }

    public function testALexemeThatStartsInTheMiddleOfACharacterMarksNothing(): void
    {
        self::assertSame('東京', CjkMarker::mark('東京', ["\x9D"], true));
    }

    public function testATextThatIsNotShownWholeIsCutAroundTheFirstMark(): void
    {
        $s = Highlighter::START;
        $e = Highlighter::STOP;
        $text = str_repeat('あ', 100) . '東京' . str_repeat('い', 200);
        $out = CjkMarker::mark($text, ['東京'], false);

        self::assertSame('… ' . str_repeat('あ', 30) . $s . '東京' . $e . str_repeat('い', 88) . ' …', $out);
        // nothing marked in a long text shown whole: the start of it, cut after AFTER characters
        self::assertSame(str_repeat('あ', 90) . ' …', CjkMarker::mark(str_repeat('あ', 300), ['東京'], true));
        // nothing marked and not whole: the same start
        self::assertSame(str_repeat('あ', 90) . ' …', CjkMarker::mark(str_repeat('あ', 300), ['東京'], false));
    }

    public function testMarkerIsLinearOnARepeatedCharacter(): void
    {
        $start = microtime(true);
        $out = CjkMarker::mark(str_repeat('東', 10000), ['東東'], true);
        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertSame(Highlighter::START . str_repeat('東', 10000) . Highlighter::STOP, $out);
    }

    public function testTheTraditionalTableIsCanonical(): void
    {
        $from = mb_str_split(\Fuzzphony\Core\Text\TraditionalSimplified::TRADITIONAL);
        self::assertCount(count($from), mb_str_split(\Fuzzphony\Core\Text\TraditionalSimplified::SIMPLIFIED));
        foreach ($from as $char) {
            $once = CjkTokenizer::fold($char, true);
            self::assertSame($once, CjkTokenizer::fold($once, true), $char);
        }
        foreach (['俱', '著', '藉', '苎', '苧'] as $left) {
            self::assertSame($left, CjkTokenizer::fold($left, true));
        }
    }

    public function testAnUnknownAnalyzerNamesTheAllowedOnes(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('Allowed: none, cjk');
        Analyzer::parse('mecab', 'x', 'title');
    }

    public function testAnIndexWithoutTheAnalyzerGetsNoCjkObjects(): void
    {
        $plain = IndexDefinition::builder('x')->fromTable('t')->field('title', 'A')->language('simple')->build();
        self::assertStringNotContainsString('cjk', new PostgresSchemaGenerator()->global($plain)->toSql() . implode('', array_map(static fn($p) => $p->toSql(), [new PostgresSchemaGenerator()->index($plain)])));
        $cjk = IndexDefinition::builder('x')->fromTable('t')->field('title', 'A', analyzer: 'cjk')->language('simple')->build();
        self::assertStringContainsString('fuzzphony_cjk_tokens', new PostgresSchemaGenerator()->global($cjk)->toSql());
    }

    public function testTheMarkerNeverMarksWhatItCannotMap(): void
    {
        $lexemes = CjkMarker::lexemes("('東京' <-> '京タ') & !'大阪' & '猫':*");
        self::assertSame(['東京', '京タ', '猫'], $lexemes);
        self::assertSame(Highlighter::START . '東京' . Highlighter::STOP . 'タワー', CjkMarker::mark('東京タワー', ['東京'], true));
        // a decomposed voiced mark composes across two characters: the per-character fold is not the fold of the text, so no mark
        self::assertSame("か\u{3099}き", CjkMarker::mark("か\u{3099}き", ['ガ'], true));
    }

    public function testTheLinkageFoldOption(): void
    {
        self::assertSame('山田太郎', CjkTokenizer::linkageText('山田 太郎'));
        $problems = [];
        $spec = Comparator::fromConfig(['comparator' => 'person_name', 'fold' => 'cjk'], 'compare.name', $problems);
        self::assertSame([], $problems);
        self::assertTrue($spec?->cjkFold);
        Comparator::fromConfig(['comparator' => 'date', 'fold' => 'cjk'], 'compare.born', $problems);
        self::assertNotSame([], $problems, 'a date has nothing to fold');
    }
}
