<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Cjk;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Core\Text\CjkTokenizer;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\TestCase;

/** PHP == SQL: CjkTokenizer against fz_cjk_fold / fz_cjk_tokens, on a fixed list and on every code point of the CJK ranges. */
final class CjkDifferentialTest extends TestCase
{
    private static Connection $connection;
    private static Names $names;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$connection = PostgresTestCase::connect();
        self::$connection->execute('DROP TABLE IF EXISTS fz_cjk_diff CASCADE');
        self::$connection->execute('CREATE TABLE fz_cjk_diff (id bigint PRIMARY KEY, title text, zh text)');
        $index = IndexDefinition::builder('cjk_diff')->fromTable('fz_cjk_diff')->field('title', 'A', analyzer: 'cjk')->language('simple')->sync('manual')->build();
        $zh = IndexDefinition::builder('cjk_diff_zh')->fromTable('fz_cjk_diff')->field('zh', 'B', analyzer: 'cjk_zh')->language('simple')->sync('manual')->build();
        (new Fuzzphony(new PostgresEngine(self::$connection), new IndexRegistry([$index, $zh])))->schema()->apply(self::$connection);
        self::$names = new Names();
    }

    /** @return iterable<string, array{string}> */
    public static function samples(): iterable
    {
        foreach ([
            'empty' => '',
            'latin' => 'Wireless USB-C receiver',
            'hiragana' => 'りんごのジュース',
            'katakana' => 'リンゴ',
            'halfwidth' => 'ｶﾀｶﾅ ﾃｽﾄ ｶﾞｷﾞｸﾞ',
            'fullwidth latin' => 'ＡＢＣ１２３ ｔｏｋｙｏ',
            'squared' => '㌔グラム ㈱東京',
            'prolonged' => 'コーヒー カレー',
            'iteration' => '人々 時々 ゝゞ',
            'mixed' => 'Tokyo 東京タワー tower東京',
            'spaced name' => '山田 太郎 と 佐藤　花子',
            'han kana joined' => "東京\n大阪\t京都",
            'hangul' => '서울에 가다 한국어',
            'hangul han' => '한국語 日本語',
            'chinese' => '我爱北京天安门',
            'one char' => '猫',
            'punctuation' => '東京、大阪。京都・奈良「名古屋」',
            'middle dot' => 'ジョン・スミス',
            'astral' => '𠮷野家 😀 東京',
            'combining' => "ガ ガ か\u{3099}",
            'accents' => 'Café Müller 東京',
            'digits' => '2025年12月9日',
            'nbsp' => "東京\u{00A0}大阪",
            'traditional' => '漢語國語 臺灣 髮 發 學習',
            'simplified' => '汉语国语 台湾 发 学习',
            'korean jamo' => '값 읽다 각 한글 ㅎㅏㄴ ㄱ',
        ] as $name => $text) {
            yield $name => [$text];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('samples')]
    public function testSamplesAgree(string $text): void
    {
        self::assertSame(CjkTokenizer::indexText($text), $this->sql($text), 'tokens of ' . json_encode($text, JSON_UNESCAPED_UNICODE));
        self::assertSame(CjkTokenizer::indexText($text, true), Coerce::str(self::$connection->fetchValue(sprintf('SELECT %s(:t)', self::$names->cjkTokensFunction(true)), ['t' => $text])), 'cjk_zh tokens');
        self::assertSame(CjkTokenizer::fold($text, true), Coerce::str(self::$connection->fetchValue(sprintf('SELECT %s(:t)', self::$names->cjkFoldFunction(true)), ['t' => $text])), 'cjk_zh fold');
        self::assertSame(CjkTokenizer::decomposeHangul($text), Coerce::str(self::$connection->fetchValue(sprintf('SELECT %s(:t)', self::$names->cjkJamoFunction()), ['t' => $text])), 'jamo');
        self::assertSame($text, CjkTokenizer::composeHangul(CjkTokenizer::decomposeHangul($text)), 'jamo round trip');
        self::assertSame(CjkTokenizer::fold($text), Coerce::str(self::$connection->fetchValue(sprintf('SELECT %s(:t)', self::$names->cjkFoldFunction()), ["t" => $text])));
    }

    /** One batch per range: every code point alone, between two Latin letters, and doubled (a bigram). */
    public function testEveryCodePointOfTheRangesAgrees(): void
    {
        $checked = 0;
        foreach ([[0x1100, 0x11FF], [0x3000, 0x30FF], [0x3130, 0x318F], [0x31F0, 0x31FF], [0x3400, 0x4DBF], [0x4E00, 0x9FFF], [0xAC00, 0xD7FF], [0xF900, 0xFAFF], [0xFF00, 0xFFEF]] as [$from, $to]) {
            $inputs = [];
            for ($c = $from; $c <= $to; ++$c) {
                if ($c >= 0xD800 && $c <= 0xDFFF) {
                    continue;
                }
                $char = mb_chr($c, 'UTF-8');
                $inputs[] = 'a' . $char . $char . 'b ' . $char;
            }
            $rows = self::$connection->fetchAll(sprintf("SELECT t, %s(t) AS tokens, %s(t) AS folded FROM unnest(string_to_array(:all, chr(30))) AS t", self::$names->cjkTokensFunction(), self::$names->cjkFoldFunction()), ['all' => implode("\x1E", $inputs)]);
            self::assertCount(count($inputs), $rows);
            foreach ($rows as $row) {
                $t = Coerce::str($row['t']);
                if (CjkTokenizer::indexText($t) !== $row['tokens'] || CjkTokenizer::fold($t) !== $row['folded']) {
                    self::fail(sprintf('U+%04X differs: php %s / sql %s', mb_ord(mb_substr($t, 1, 1, 'UTF-8'), 'UTF-8'), json_encode(CjkTokenizer::indexText($t), JSON_UNESCAPED_UNICODE), json_encode($row['tokens'], JSON_UNESCAPED_UNICODE)));
                }
                ++$checked;
            }
        }
        self::assertGreaterThan(40000, $checked);
    }

    /** Linear indexing: a 100,000-character run (82 s with the old substr() scan) takes a fraction of a second and equals the PHP twin. */
    public function testLongRunIsLinearAndAgrees(): void
    {
        $text = str_repeat("東京タワー大阪", 14000) . ' tail';
        $start = microtime(true);
        $sql = $this->sql($text);
        self::assertLessThan(5.0, microtime(true) - $start);
        self::assertSame(CjkTokenizer::indexText($text), $sql);
    }

    /** Random strings over CJK, Latin, space and kana: PHP == SQL. */
    public function testRandomStringsAgree(): void
    {
        mt_srand(117);
        $pool = ['東', '京', 'タ', 'ワ', 'ー', 'a', 'B', ' ', 'り', 'ん', '한', '글', '1', '々', '、', '･', 'ｶ'];
        for ($i = 0; $i < 300; ++$i) {
            $text = '';
            for ($j = mt_rand(0, 40), $n = count($pool); $j > 0; --$j) {
                $text .= $pool[mt_rand(0, $n - 1)];
            }
            self::assertSame(CjkTokenizer::indexText($text), $this->sql($text), (string) json_encode($text, JSON_UNESCAPED_UNICODE));
        }
    }

    private function sql(string $text): string
    {
        return Coerce::str(self::$connection->fetchValue(sprintf('SELECT %s(:t)', self::$names->cjkTokensFunction()), ['t' => $text]));
    }
}
