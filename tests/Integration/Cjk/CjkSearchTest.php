<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\Cjk;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\Tests\Integration\PostgresTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The cjk analyzer end to end in the core search: a small Japanese / Korean / Chinese corpus. Mechanics only for ko and zh. */
final class CjkSearchTest extends TestCase
{
    private const array ROWS = [
        1 => ['東京タワー', '東京都港区にある赤い電波塔。観光客に人気です。', 'Kanto'],
        2 => ['東京スカイツリー', '墨田区にある世界一高い電波塔', 'Kanto'],
        3 => ['京都駅', '京都市の中心にある大きな駅', 'Kansai'],
        4 => ['大阪城公園', '大阪市中央区にある公園と城', 'Kansai'],
        5 => ['りんごジュース', '青森県産のりんごを使ったジュース', 'Aomori'],
        6 => ['リンゴのパイ', '焼きたてのアップルパイ', 'Aomori'],
        7 => ['林檎酢', '健康のための果実酢', 'Aomori'],
        8 => ['黒猫のタンゴ', 'ねこの歌', 'Music'],
        9 => ['ｶﾞｰﾃﾞﾝ ﾁｪｱ', '庭のための椅子', 'Home'],
        10 => ['ＵＳＢ充電器', 'Wireless USB-C charger 急速充電', 'Home'],
        11 => ['コーヒーカップ', 'マグカップとコーヒー', 'Home'],
        12 => ['山田 太郎', '営業部', 'Staff'],
        13 => ['山田太郎', '開発部', 'Staff'],
        14 => ['佐藤花子', '山田さんの同僚', 'Staff'],
        15 => ['Tokyo 東京タワー ミニチュア', 'お土産', 'Kanto'],
        16 => ['서울 지하철', '서울에 있는 지하철 노선도', 'Korea'],
        17 => ['한국어 사전', '한국어를 배우는 사람들을 위한 사전', 'Korea'],
        18 => ['北京烤鸭', '北京的著名菜肴', 'China'],
        19 => ['我爱北京天安门', '中国的首都', 'China'],
        20 => ['日本語の本', '本棚にある日本語の辞書', 'Books'],
        21 => ['人々の暮らし', '時々雨が降る', 'Books'],
        22 => ['東京都庁', '新宿区にある都庁舎', 'Kanto'],
        23 => ['猫', '一文字だけ', 'Misc'],
        24 => ['子猫と黒い猫', 'ねこ', 'Misc'],
    ];

    private Connection $connection;
    private Fuzzphony $fuzzphony;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = PostgresTestCase::connect();
        $this->connection->execute('DROP TABLE IF EXISTS fz_cjk_doc CASCADE');
        $this->connection->execute('DROP TABLE IF EXISTS fuzzphony_cjk_products, fuzzphony_cjk_products__next, fuzzphony_cjk_products__changes CASCADE');
        $this->connection->execute('CREATE TABLE fz_cjk_doc (id bigint PRIMARY KEY, title text NOT NULL, body text NOT NULL, region text NOT NULL)');
        foreach (self::ROWS as $id => [$title, $body, $region]) {
            $this->connection->execute('INSERT INTO fz_cjk_doc (id, title, body, region) VALUES (:id, :t, :b, :r)', ['id' => $id, 't' => $title, 'b' => $body, 'r' => $region]);
        }
        $index = IndexDefinition::builder('cjk_products')->fromTable('fz_cjk_doc')->field('title', 'A', fuzzy: true, analyzer: 'cjk')->field('body', 'B', analyzer: 'cjk')->field('region', 'C')
            ->language('simple')->sync('manual')
            ->synonyms([['林檎', 'りんご', 'リンゴ']])->build();
        $this->fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$index]));
        $this->fuzzphony->schema()->apply($this->connection);
        $this->fuzzphony->reindex('cjk_products');
    }

    public function testTheDoctorChecksTheCjkFunctionsAndTheFoldOfThePhpSide(): void
    {
        $checks = [];
        foreach ($this->fuzzphony->inspect('cjk_products')->checks as $check) {
            $checks[$check->name] = $check;
        }

        foreach (['CJK fold function', 'CJK tokens function', 'CJK jamo function', 'CJK normaliser function'] as $name) {
            self::assertSame(\Fuzzphony\Core\Inspection\CheckStatus::Ok, $checks[$name]->status ?? null, $name);
        }
        self::assertArrayNotHasKey('CJK fold function (cjk_zh)', $checks);
        self::assertSame(extension_loaded('intl') ? \Fuzzphony\Core\Inspection\CheckStatus::Ok : \Fuzzphony\Core\Inspection\CheckStatus::Warning, $checks['CJK fold (PHP)']->status);

        $this->connection->execute('DROP TABLE IF EXISTS fz_cjk_doc, fuzzphony_cjk_zh, fuzzphony_cjk_zh__next, fuzzphony_cjk_zh__changes CASCADE');
        $this->connection->execute('CREATE TABLE fz_cjk_doc (id bigint PRIMARY KEY, title text NOT NULL)');
        $zh = IndexDefinition::builder('cjk_zh')->fromTable('fz_cjk_doc')->field('title', 'A', analyzer: 'cjk_zh')->language('simple')->sync('manual')->build();
        $fuzzphony = new Fuzzphony(new PostgresEngine($this->connection), new IndexRegistry([$zh]));
        $fuzzphony->schema()->apply($this->connection);
        $names = array_map(static fn($c): string => $c->name, $fuzzphony->inspect('cjk_zh')->checks);
        self::assertContains('CJK fold function (cjk_zh)', $names);
        self::assertContains('CJK tokens function (cjk_zh)', $names);
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function queries(): iterable
    {
        yield 'word inside a run' => ['タワー', [1, 15]];
        yield 'two characters' => ['東京', [1, 2, 15, 22]];
        yield 'three characters is a phrase of bigrams' => ['東京都', [1, 22]];
        yield 'run in the middle of a body' => ['電波塔', [1, 2]];
        yield 'one character' => ['猫', [8, 23, 24]];
        yield 'one character that only ends a run' => ['京', [1, 2, 3, 15, 18, 19, 22]];
        yield 'kana fold: hiragana finds katakana' => ['りんご', [5, 6, 7]];
        yield 'kana fold: katakana finds hiragana' => ['リンゴ', [5, 6, 7]];
        yield 'synonym kanji' => ['林檎', [5, 6, 7]];
        yield 'half-width katakana in the data' => ['ガーデン', [9]];
        yield 'half-width query' => ['ｶﾞｰﾃﾞﾝ', [9]];
        yield 'full-width latin in the data' => ['usb', [10]];
        yield 'full-width query' => ['ＵＳＢ', [10]];
        yield 'prolonged sound mark' => ['コーヒー', [11]];
        yield 'name written without a space finds the spaced one' => ['山田太郎', [12, 13]];
        yield 'name written with a space' => ['山田 太郎', [12, 13]];
        yield 'phrase' => ['"東京 タワー"', [1, 15]];
        yield 'exclusion' => ['東京 -タワー', [2, 22]];
        yield 'field scope' => ['title:電波塔', []];
        yield 'field scope body' => ['body:電波塔', [1, 2]];
        yield 'field scope title' => ['title:東京', [1, 2, 15, 22]];
        yield 'mixed script keeps the Latin word' => ['tokyo', [15]];
        yield 'mixed script, both parts' => ['tokyo 東京タワー', [15]];
        yield 'latin word of a cjk field' => ['wireless', [10]];
        yield 'korean with a particle' => ['서울', [16]];
        yield 'korean word' => ['한국어', [17]];
        yield 'chinese' => ['北京', [18, 19]];
        yield 'chinese phrase' => ['天安门', [19]];
        yield 'iteration mark' => ['人々', [21]];
        yield 'no match' => ['札幌', []];
        yield 'punctuation does not count' => ['東京、', [1, 2, 15, 22]];
        yield 'plain field word' => ['kansai', [3, 4]];
    }

    /** @param list<int> $expected */
    #[DataProvider('queries')]
    public function testQueriesFindWhatTheyShould(string $query, array $expected): void
    {
        self::assertEqualsCanonicalizing($expected, $this->ids($query));
    }

    /**
     * Relevance as a reader judges it (documents that have the word as a word), not as the bigram index returns it: `京都` is also inside 東京都.
     *
     * @return iterable<string, array{string, list<int>}>
     */
    public static function judged(): iterable
    {
        yield '京都' => ['京都', [3]];
        yield '東京' => ['東京', [1, 2, 15, 22]];
        yield '大阪' => ['大阪', [4]];
        yield '電波塔' => ['電波塔', [1, 2]];
        yield '猫' => ['猫', [8, 23, 24]];
        yield 'りんご' => ['りんご', [5, 6, 7]];
        yield '山田' => ['山田', [12, 13, 14]];
        yield 'コーヒー' => ['コーヒー', [11]];
        yield '日本語' => ['日本語', [20]];
        yield '公園' => ['公園', [4]];
        yield 'タワー' => ['タワー', [1, 15]];
        yield '都庁' => ['都庁', [22]];
        yield 'boundary: 都港 spans 東京都 and 港区' => ['都港', []];
        yield 'boundary: 京タ spans 東京 and タワー' => ['京タ', []];
    }

    public function testJudgedRelevance(): void
    {
        $recall = $relevant = $found = $returned = 0;
        foreach (self::judged() as [$query, $expected]) {
            $got = $this->ids($query);
            $relevant += count($expected);
            $returned += count($got);
            $found += count(array_intersect($expected, $got));
        }
        @mkdir(sys_get_temp_dir() . '/fz117', 0777, true);
        file_put_contents(sys_get_temp_dir() . '/fz117/metrics-ja-judged.json', json_encode(['recall' => $found / $relevant, 'precision' => $found / $returned, 'relevant' => $relevant, 'returned' => $returned, 'found' => $found]));
        self::assertGreaterThanOrEqual(0.95, $found / $relevant);
        self::assertGreaterThanOrEqual(0.75, $found / $returned);
    }

    public function testHighlightMarksTheOriginalText(): void
    {
        $hits = $this->fuzzphony->in('cjk_products')->query('タワー')->highlight('title', 'body')->thresholds(['typo' => ['mode' => 'never']])->get();
        foreach ($hits as $hit) {
            if ($hit->id === 1) {
                self::assertSame('東京<mark>タワー</mark>', $hit->highlights['title']);
            }
        }
        $hits = $this->fuzzphony->in('cjk_products')->query('りんご')->highlight('title')->thresholds(['typo' => ['mode' => 'never']])->get();
        $marks = [];
        foreach ($hits as $hit) {
            $marks[$hit->id] = $hit->highlights['title'];
        }
        self::assertSame('<mark>りんご</mark>ジュース', $marks[5]);
        self::assertSame('<mark>リンゴ</mark>のパイ', $marks[6]);
        self::assertSame('<mark>林檎</mark>酢', $marks[7]);
    }

    public function testHighlightWithAWidthChangeMarksTheOriginalCharacters(): void
    {
        $hits = $this->fuzzphony->in('cjk_products')->query('ＵＳＢ')->highlight('title')->thresholds(['typo' => ['mode' => 'never']])->get();
        foreach ($hits as $hit) {
            self::assertSame('<mark>ＵＳＢ</mark>充電器', $hit->highlights['title']);
        }
    }

    public function testACompletionFromTheVocabulary(): void
    {
        $words = $this->fuzzphony->complete('cjk_products', '東京タ', 5, system: true);
        self::assertContains('東京タワー', $words);
    }

    public function testATypoInAKanaWord(): void
    {
        $ids = $this->fuzzphony->in('cjk_products')->query('コーヒーカツプ')->get()->ids();
        self::assertContains(11, $ids);
    }

    /** A plain field of an index with a cjk field keeps its text whole (one lexeme), so an unscoped query also looks up the plain form. */
    public function testPlainFieldNextToCjkFieldStillMatches(): void
    {
        $this->connection->execute("INSERT INTO fz_cjk_doc (id, title, body, region) VALUES (99, 'x', 'y', '東京タワー')");
        $this->fuzzphony->reindex('cjk_products');
        self::assertContains(99, $this->ids('東京タワー'));
        self::assertContains(99, $this->ids('region:東京タワー'));
        self::assertNotContains(99, $this->ids('title:東京タワー'));
        self::assertEqualsCanonicalizing([1, 15], array_values(array_diff($this->ids('東京タワー'), [99])));
    }

    /** @return list<int|string> */
    private function ids(string $query): array
    {
        return $this->fuzzphony->in('cjk_products')->query($query)->thresholds(['typo' => ['mode' => 'never']])->get()->ids();
    }
}
