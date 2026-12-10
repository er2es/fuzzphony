<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Cjk;

use PHPUnit\Framework\Attributes\DataProvider;

/** Korean (Hangul syllables, particles attached to words) end to end in the core search. */
final class CjkKoreanTest extends CjkCorpusTestCase
{
    #[\Override]
    protected static function corpus(): string
    {
        return 'cjk_ko';
    }

    #[\Override]
    protected static function rows(): array
    {
        return [
            1 => ['서울 지하철 노선도', '서울에 있는 지하철 노선도입니다', 'metro'],
            2 => ['서울시청', '서울시청 앞 광장에서 열리는 행사', 'city'],
            3 => ['부산 해수욕장', '부산에 있는 해수욕장은 여름에 인기가 많다', 'travel'],
            4 => ['한국어 사전', '한국어를 배우는 사람들을 위한 사전', 'edu'],
            5 => ['한국어 문법', '한국어의 문법을 쉽게 설명한다', 'edu'],
            6 => ['일본어 회화', '일본어를 배우는 방법', 'edu'],
            7 => ['김치찌개 레시피', '김치찌개를 맛있게 끓이는 방법', 'food'],
            8 => ['된장찌개 레시피', '된장찌개와 김치', 'food'],
            9 => ['대한민국 헌법', '대한민국의 수도는 서울이다', 'law'],
            10 => ['컴퓨터 수리 센터', '컴퓨터와 노트북을 수리합니다', 'tech'],
            11 => ['핸드폰 케이스', '핸드폰과 충전기 액세서리', 'tech'],
            12 => ['도서관 이용 안내', '도서관에서 책을 빌릴 수 있습니다', 'lib'],
            13 => ['ＵＳＢ 충전기', '고속 충전 USB-C 충전기', 'tech'],
            14 => ['서울대학교', '서울에 있는 국립대학교', 'edu'],
            15 => ['사과 주스', '사과와 배로 만든 주스', 'food'],
            16 => ['K-pop 콘서트', '케이팝 콘서트 티켓', 'music'],
        ];
    }

    #[\Override]
    protected static function synonyms(): array
    {
        return [['group', ['핸드폰', '휴대폰', '스마트폰']]];
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function cases(): iterable
    {
        yield 'word with particles in the data' => ['서울', [1, 2, 9, 14]];
        yield 'word that starts a longer word' => ['서울시', [2]];
        yield 'phrase with a particle' => ['서울에', [1, 14]];
        yield 'three syllables' => ['한국어', [4, 5]];
        yield 'two syllables' => ['한국', [4, 5]];
        yield 'query with the particle of the data' => ['문법을', [5]];
        yield 'stem finds the particle form' => ['문법', [5]];
        yield 'the particle of the query is not in the data' => ['한국어가', []];
        yield 'one syllable is a prefix' => ['서', [1, 2, 9, 11, 12, 14, 16]];
        yield 'exclusion' => ['한국어 -문법', [4]];
        yield 'field scope title' => ['title:서울', [1, 2, 14]];
        yield 'field scope body' => ['body:서울', [1, 2, 9, 14]];
        yield 'field scope on a word of the title' => ['title:찌개', [7, 8]];
        yield 'synonym group' => ['휴대폰', [11]];
        yield 'full-width Latin in the data' => ['usb', [13]];
        yield 'full-width Latin in the query' => ['ＵＳＢ', [13]];
        yield 'Latin and Hangul' => ['usb 충전기', [13]];
        yield 'mixed script title' => ['k-pop', [16]];
        yield 'phrase of two words' => ['"한국어 문법"', [5]];
        yield 'compatibility jamo are folded' => ['ㅎㅏㄴ', []];
        yield 'no match' => ['제주', []];
        yield 'noise by design: a bigram inside a longer word' => ['대학', [14]];
    }

    /** @param list<int> $expected */
    #[DataProvider('cases')]
    public function testQueries(string $query, array $expected): void
    {
        self::assertEqualsCanonicalizing($expected, $this->ids($query));
    }

    public function testRecallAndPrecision(): void
    {
        $m = $this->measure('ko', self::cases());
        self::assertSame(1.0, $m['recall']);
        self::assertGreaterThanOrEqual(0.95, $m['precision']);
    }

    /** @return iterable<string, array{string, list<int>}> a misspelt word, the documents it should find (a wrong syllable) */
    public static function typos(): iterable
    {
        yield '한구어 for 한국어' => ['한구어', [4, 5]];
        yield '김치찌게 for 김치찌개' => ['김치찌게', [7]];
        yield '컴퓨타 for 컴퓨터' => ['컴퓨타', [10]];
        yield '핸드픈 for 핸드폰' => ['핸드픈', [11]];
        yield '도서간 for 도서관' => ['도서간', [12]];
        yield '대한민곡 for 대한민국' => ['대한민곡', [9]];
    }

    /** @param list<int> $expected */
    #[DataProvider('typos')]
    public function testATypoInAWordOfThreeOrMoreSyllables(string $query, array $expected): void
    {
        $got = $this->ids($query, true);
        self::assertEqualsCanonicalizing($expected, array_values(array_intersect($got, $expected)), 'found');
        self::assertSame([], array_values(array_diff($got, $expected)), 'nothing else');
    }

    /**
     * Relevance as a reader judges it (documents that have the word, with or without a particle), not as the bigram index returns it.
     *
     * @return iterable<string, array{string, list<int>}>
     */
    public static function judged(): iterable
    {
        yield '서울' => ['서울', [1, 2, 9, 14]];
        yield '한국어' => ['한국어', [4, 5]];
        yield '문법' => ['문법', [5]];
        yield '김치' => ['김치', [7, 8]];
        yield '찌개' => ['찌개', [7, 8]];
        yield '컴퓨터' => ['컴퓨터', [10]];
        yield '도서관' => ['도서관', [12]];
        yield '사과' => ['사과', [15]];
        yield '대학교' => ['대학교', [14]];
        yield '헌법' => ['헌법', [9]];
        yield '충전기' => ['충전기', [11, 13]];
        yield 'boundary: 울시 spans 서울 and 시청' => ['울시', []];
        yield 'boundary: 국어 is a word, not in this corpus (한국어)' => ['국어', []];
        yield 'boundary: 치찌 spans 김치 and 찌개' => ['치찌', []];
    }

    public function testJudgedRelevance(): void
    {
        $m = $this->measure('ko-judged', self::judged());
        self::assertGreaterThanOrEqual(0.95, $m['recall']);
        self::assertGreaterThanOrEqual(0.75, $m['precision']);
    }

    public function testHighlightMarksTheWordInsideAParticleForm(): void
    {
        $r = [];
        foreach ($this->fuzzphony->in('cjk_ko')->query('한국어')->highlight('title', 'body')->thresholds(['typo' => ['mode' => 'never']])->get() as $hit) {
            $r[$hit->id] = $hit->highlights;
        }
        self::assertSame('<mark>한국어</mark> 사전', $r[4]['title']);
        self::assertSame('<mark>한국어</mark>를 배우는 사람들을 위한 사전', $r[4]['body']);
    }

    public function testCompletionOfAWordAndOfAPartialSyllable(): void
    {
        $words = $this->fuzzphony->complete('cjk_ko', '서울', 8, system: true);
        self::assertContains('서울시청', $words);
        self::assertContains('서울대학교', $words);
        self::assertContains('서울시청', $this->fuzzphony->complete('cjk_ko', '서울시ㅊ', 8, system: true), 'a syllable still being typed (its first jamo)');
    }

    public function testDidYouMeanShowsSyllables(): void
    {
        $result = $this->fuzzphony->in('cjk_ko')->query('컴퓨타')->get();
        foreach ([$result->didYouMean, $result->correctedTo] as $shown) {
            if ($shown !== null) {
                self::assertSame(0, preg_match('/[\x{1100}-\x{11FF}]/u', $shown), 'composed syllables, not conjoining jamo: ' . $shown);
            }
        }
        self::assertContains(10, $result->ids());
    }
}
