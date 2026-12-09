<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Cjk;

use PHPUnit\Framework\Attributes\DataProvider;

/** Chinese, simplified and traditional together (a folded table of common characters), end to end in the core search. */
final class CjkChineseTest extends CjkCorpusTestCase
{
    #[\Override]
    protected static function corpus(): string
    {
        return 'cjk_zh';
    }

    #[\Override]
    protected static function analyzer(): string
    {
        return 'cjk_zh';
    }

    #[\Override]
    protected static function rows(): array
    {
        return [
            1 => ['北京烤鸭', '北京的著名菜肴，皮脆肉嫩', 'food'],
            2 => ['北京烤鴨', '北京的著名菜餚', 'food'],
            3 => ['我爱北京天安门', '中国的首都，天安门广场很大', 'culture'],
            4 => ['上海外滩', '上海的著名景点，黄浦江边', 'travel'],
            5 => ['學習漢語', '學習漢語需要耐心', 'edu'],
            6 => ['学习汉语', '学习汉语需要耐心', 'edu'],
            7 => ['电脑维修中心', '笔记本电脑和台式电脑', 'tech'],
            8 => ['電腦維修中心', '筆記本電腦和桌上型電腦', 'tech'],
            9 => ['计算机科学', '计算机科学与技术', 'edu'],
            10 => ['軟體工程', '軟體開發與測試', 'tech'],
            11 => ['软件工程', '软件开发与测试', 'tech'],
            12 => ['iPhone 手机壳', '保护手机的外壳，ＡＢＣ品牌', 'tech'],
            13 => ['北京大学', '中国著名的大学', 'edu'],
            14 => ['南京路步行街', '上海最繁华的商业街', 'travel'],
            15 => ['京剧脸谱', '京剧是中国的国粹', 'culture'],
            16 => ['中国茶叶', '绿茶红茶乌龙茶', 'food'],
            17 => ['台灣小吃', '台北夜市有很多小吃', 'food'],
            18 => ['臺北故宮', '台北的博物院', 'travel'],
            19 => ['发财树', '一种常见的室内植物', 'plant'],
            20 => ['頭髮護理', '洗髮水和護髮素', 'beauty'],
            21 => ['２０２５年新年', '新年快乐', 'misc'],
            22 => ['汉堡包', '快餐汉堡', 'food'],
        ];
    }

    #[\Override]
    protected static function synonyms(): array
    {
        return [['group', ['软件', '软体']]];
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function cases(): iterable
    {
        yield 'word in a run' => ['北京', [1, 2, 3, 13]];
        yield 'simplified query finds traditional text' => ['学习汉语', [5, 6]];
        yield 'traditional query finds simplified text' => ['學習漢語', [5, 6]];
        yield 'two characters, simplified' => ['电脑', [7, 8]];
        yield 'two characters, traditional' => ['電腦', [7, 8]];
        yield 'three characters' => ['计算机', [9]];
        yield 'three characters, traditional' => ['計算機', [9]];
        yield 'traditional variant of a place' => ['台湾', [17]];
        yield 'one traditional character folds to the simplified' => ['臺北', [17, 18]];
        yield 'phrase' => ['天安门广场', [3]];
        yield 'phrase, traditional' => ['天安門廣場', [3]];
        yield 'one character is a prefix' => ['京', [1, 2, 3, 13, 14, 15]];
        yield 'exclusion' => ['北京 -烤鸭', [3, 13]];
        yield 'field scope title' => ['title:北京', [1, 2, 3, 13]];
        yield 'field scope body' => ['body:北京', [1, 2]];
        yield 'field scope finds nothing in the other field' => ['body:发财', []];
        yield 'synonym group (mainland and Taiwan word)' => ['软件', [10, 11]];
        yield 'full-width digits in the data' => ['2025', [21]];
        yield 'full-width digits in the query' => ['２０２５', [21]];
        yield 'full-width Latin in the data' => ['abc', [12]];
        yield 'Latin word of a Chinese title' => ['iphone', [12]];
        yield 'Latin and Chinese in one word' => ['iPhone手机', [12]];
        yield 'two terms' => ['北京 大学', [13]];
        yield 'no match' => ['深圳', []];
        yield 'noise by design: a bigram inside a longer word' => ['科学', [9]];
        yield 'one character, simplified and traditional forms' => ['发', [10, 11, 19, 20]];
    }

    /** @param list<int> $expected */
    #[DataProvider('cases')]
    public function testQueries(string $query, array $expected): void
    {
        self::assertEqualsCanonicalizing($expected, $this->ids($query));
    }

    public function testRecallAndPrecision(): void
    {
        $m = $this->measure('zh', self::cases());
        self::assertSame(1.0, $m['recall']);
        self::assertGreaterThanOrEqual(0.95, $m['precision']);
    }

    /**
     * Relevance as a reader judges it (documents that have the word as a word), not as the bigram index returns it: a query that is
     * a piece of two words (`京大` in 北京大学) is where the bigram method is noisy.
     *
     * @return iterable<string, array{string, list<int>}>
     */
    public static function judged(): iterable
    {
        yield '北京' => ['北京', [1, 2, 3, 13]];
        yield '南京' => ['南京', [14]];
        yield '京剧' => ['京剧', [15]];
        yield '电脑' => ['电脑', [7, 8]];
        yield '科学' => ['科学', [9]];
        yield '大学' => ['大学', [13]];
        yield '学习' => ['学习', [5, 6]];
        yield '手机' => ['手机', [12]];
        yield '汉堡' => ['汉堡', [22]];
        yield '中国' => ['中国', [3, 13, 15, 16]];
        yield '台北' => ['台北', [17, 18]];
        yield '軟體' => ['軟體', [10]];
        yield 'boundary: 京大 is not a word (北京大学)' => ['京大', []];
        yield 'boundary: 安门 is not a word (天安门)' => ['安门', []];
        yield 'boundary: 京烤 spans 北京 and 烤鸭' => ['京烤', []];
    }

    public function testJudgedRelevance(): void
    {
        $m = $this->measure('zh-judged', self::judged());
        self::assertGreaterThanOrEqual(0.95, $m['recall']);
        self::assertGreaterThanOrEqual(0.75, $m['precision']);
    }

    public function testHighlightMarksTheOriginalCharacters(): void
    {
        $marks = [];
        foreach ($this->fuzzphony->in('cjk_zh')->query('學習')->highlight('title')->thresholds(['typo' => ['mode' => 'never']])->get() as $hit) {
            $marks[$hit->id] = $hit->highlights['title'];
        }
        self::assertSame('<mark>學習</mark>漢語', $marks[5]);
        self::assertSame('<mark>学习</mark>汉语', $marks[6]);
    }

    public function testCompletionOffersTheWordsAsStored(): void
    {
        $words = $this->fuzzphony->complete('cjk_zh', '北京烤', 5, system: true);
        self::assertContains('北京烤鸭', $words);
        self::assertContains('北京烤鴨', $words);
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function typos(): iterable
    {
        yield 'one wrong character in five' => ['计算几科学', [9]];
        yield 'one wrong character in four: not found (trigrams of Han text are too few)' => ['电恼维修', []];
        yield 'one wrong character in five, other text: not found' => ['天安们广场', []];
        yield 'one wrong character in two (not a typo, another word)' => ['电恼', []];
    }

    /** @param list<int> $expected */
    #[DataProvider('typos')]
    public function testTypos(string $query, array $expected): void
    {
        self::assertEqualsCanonicalizing($expected, $this->ids($query, true));
    }
}
