<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The /languages page: the multilingual catalogue (sql/lang_product.sql), one index per language, and read-only
 * SQL that shows what PostgreSQL makes of the words of a query with the index's text search configuration.
 *
 * Every value that reaches SQL is a bound parameter; the configuration names come from the LANGUAGES list only.
 */
final readonly class Languages
{
    /**
     * code => settings. `config` is what `fuzzphony:schema --apply` creates for the index in Fuzzphony's schema
     * (`fuzzphony`, see config/packages/fuzzphony.yaml): the built-in configuration, stop words dropped, then unaccent
     * before the stemmer. The qualified name casts to regconfig without depending on the search_path. `builtin` is the
     * configuration it copies (used to show what folding changed).
     * Preset captions mark words with backticks; the template renders those as <code>.
     */
    public const array LANGUAGES = [
        'en' => [
            'name' => 'English', 'native' => 'English', 'index' => 'lang_en', 'config' => 'fuzzphony.fuzzphony_english', 'builtin' => 'english',
            'presets' => [
                ['kind' => 'plural', 'q' => 'drills', 'caption' => '`drills` finds `drill`: the stemmer cuts the plural -s.'],
                ['kind' => 'word form', 'q' => 'running', 'caption' => '`running` finds `run` and `runs`: -ing is stemmed away too.'],
                ['kind' => 'accents', 'q' => 'creme brulee', 'caption' => '`creme brulee` finds `Crème Brûlée`: accents are removed before indexing.'],
                ['kind' => 'stop words', 'q' => 'a lamp for the desk', 'caption' => '`a`, `for` and `the` are ignored, so only `lamp` and `desk` have to match.'],
                ['kind' => 'typo', 'q' => 'hedphones', 'caption' => '`hedphones` still finds `Headphones`: typo tolerance compares letter triples.'],
                ['kind' => 'irregular form: not matched', 'q' => 'mice', 'caption' => '`mice` does not find `mouse`: stemmers only cut regular endings.'],
            ],
        ],
        'de' => [
            'name' => 'German', 'native' => 'Deutsch', 'index' => 'lang_de', 'config' => 'fuzzphony.fuzzphony_german', 'builtin' => 'german',
            'presets' => [
                ['kind' => 'plural', 'q' => 'Häuser', 'caption' => '`Häuser` finds `Haus`: the umlaut is folded, then the plural ending stemmed.'],
                ['kind' => 'plural', 'q' => 'Mäuse', 'caption' => '`Mäuse` finds `Maus`, although in English `mice` cannot find `mouse`.'],
                ['kind' => 'plural', 'q' => 'Bücher', 'caption' => '`Bücher` finds both books called `Buch`.'],
                ['kind' => 'stop words', 'q' => 'die Tasche aus Filz', 'caption' => '`die` and `aus` are German stop words: only `Tasche` and `Filz` have to match.'],
                ['kind' => 'accents', 'q' => 'Kuhlbox', 'caption' => '`Kuhlbox`, typed without the umlaut, finds `Kühlbox`.'],
                ['kind' => 'typo', 'q' => 'Kafeemaschine', 'caption' => '`Kafeemaschine` (one f missing) finds `Kaffeemaschine`.'],
            ],
        ],
        'fr' => [
            'name' => 'French', 'native' => 'Français', 'index' => 'lang_fr', 'config' => 'fuzzphony.fuzzphony_french', 'builtin' => 'french',
            'presets' => [
                ['kind' => 'plural', 'q' => 'chevaux', 'caption' => '`chevaux` finds `cheval`: the French stemmer knows the -aux plural.'],
                ['kind' => 'plural', 'q' => 'crèmes', 'caption' => '`crèmes` finds every `crème`, singular or plural.'],
                ['kind' => 'accents', 'q' => 'ecouteurs', 'caption' => '`ecouteurs` without the accent finds `Écouteurs`.'],
                ['kind' => 'stop words', 'q' => 'sac pour le vélo', 'caption' => '`pour` and `le` are ignored: only `sac` and `vélo` have to match.'],
                ['kind' => 'accented stop word', 'q' => 'machine à café', 'caption' => '`à` is a stop word too, accent and all: only `machine` and `café` have to match.'],
                ['kind' => 'typo', 'q' => 'aspirater', 'caption' => '`aspirater` still finds `Aspirateur`.'],
            ],
        ],
        'es' => [
            'name' => 'Spanish', 'native' => 'Español', 'index' => 'lang_es', 'config' => 'fuzzphony.fuzzphony_spanish', 'builtin' => 'spanish',
            'presets' => [
                ['kind' => 'plural', 'q' => 'canciones', 'caption' => '`canciones` finds `canción`: accent folded, plural stemmed.'],
                ['kind' => 'accents', 'q' => 'lampara', 'caption' => '`lampara` without the accent finds `Lámpara` and `Lámparas`.'],
                ['kind' => 'accents', 'q' => 'raton', 'caption' => '`raton` finds `Ratón`.'],
                ['kind' => 'stop words', 'q' => 'funda para el móvil', 'caption' => '`para` and `el` are ignored: only `funda` and `móvil` have to match.'],
                ['kind' => 'typo', 'q' => 'bicicelta', 'caption' => '`bicicelta` (two letters swapped) finds `Bicicleta`.'],
            ],
        ],
        'hu' => [
            'name' => 'Hungarian', 'native' => 'Magyar', 'index' => 'lang_hu', 'config' => 'fuzzphony.fuzzphony_hungarian', 'builtin' => 'hungarian',
            'presets' => [
                ['kind' => 'plural', 'q' => 'házak', 'caption' => '`házak` finds `ház`: the Hungarian stemmer reduces the plural.'],
                ['kind' => 'plural', 'q' => 'könyvek', 'caption' => '`könyvek` finds `Könyv`.'],
                ['kind' => 'accent folding', 'q' => 'egerek', 'caption' => '`egerek` finds `egér` only because accents are removed before stemming.'],
                ['kind' => 'accents', 'q' => 'kavefozo', 'caption' => '`kavefozo`, typed without accents, finds `Kávéfőző`.'],
                ['kind' => 'stop words', 'q' => 'lámpa az asztalra', 'caption' => '`az` is ignored and `asztalra` (onto the desk) is stemmed to `asztal`.'],
                ['kind' => 'typo', 'q' => 'kenyérpritó', 'caption' => '`kenyérpritó` still finds `Kenyérpirító`.'],
            ],
        ],
        // Japanese, Chinese and Korean: `analyzer: cjk` (experimental) on the text fields, language: simple. `config` is the text search
        // configuration of the index; the words are not stemmed, they are cut into two-character tokens (see analyseCjk()).
        'ja' => [
            'name' => 'Japanese', 'native' => '日本語', 'index' => 'lang_ja', 'config' => 'fuzzphony.fuzzphony_simple', 'builtin' => 'simple', 'cjk' => true,
            'presets' => [
                ['kind' => 'no spaces', 'q' => 'コードレスドリル', 'caption' => '`コードレスドリル`, typed as one run, finds `コードレスドリル 18V`: both are cut into the same two-character tokens.'],
                ['kind' => 'no spaces', 'q' => 'ワイヤレスマウス', 'caption' => '`ワイヤレスマウス` finds the mouse, and `ワイヤレス` alone finds every wireless product.'],
                ['kind' => 'hiragana', 'q' => 'こーひーめーかー', 'caption' => '`こーひーめーかー` in hiragana finds `コーヒーメーカー`: hiragana is folded to katakana.'],
                ['kind' => 'half-width kana', 'q' => 'ﾏｳｽ', 'caption' => '`ﾏｳｽ` in half-width kana finds every `マウス`: the width forms are folded.'],
                ['kind' => 'full-width', 'q' => 'ＬＥＤデスクライト', 'caption' => '`ＬＥＤデスクライト` with full-width letters finds `LEDデスクライト`: the width forms are folded.'],
                ['kind' => 'Latin and Japanese', 'q' => 'USB ハブ', 'caption' => '`USB ハブ` mixes a Latin word with katakana; the space between them is kept, the Latin word is an ordinary word.'],
                ['kind' => 'synonym', 'q' => 'ヘッドフォン', 'caption' => '`ヘッドフォン` finds `ヘッドホン` through a synonym group: a spelling variant is not folded.'],
                ['kind' => 'typo', 'q' => 'コーヒメーカー', 'caption' => '`コーヒメーカー` (a long vowel mark missing) still finds `コーヒーメーカー`.'],
                ['kind' => 'other word: not matched', 'q' => Examples::CJK_LIMITS['ja']['a different word for the same thing'], 'caption' => '`無線マウス` (wireless mouse, with the kanji word) does not find `ワイヤレスマウス`: the catalogue spells it in katakana and no synonym joins them.'],
                ['kind' => 'meaning: not matched', 'q' => Examples::CJK_LIMITS['ja']['a meaning, not the characters'], 'caption' => '`ポインティングデバイス` (pointing device) means a mouse, but shares no characters with any product: a search matches characters, not meaning.'],
                ['kind' => 'no word boundary: not matched', 'q' => Examples::CJK_LIMITS['ja']['a known word glued to another'], 'caption' => '`光学マウス` (optical mouse) holds the known word `マウス`, but the run is not cut into words, so `光学` has to be there too.'],
            ],
        ],
        'zh' => [
            'name' => 'Chinese', 'native' => '中文', 'index' => 'lang_zh', 'config' => 'fuzzphony.fuzzphony_simple', 'builtin' => 'simple', 'cjk' => true,
            'presets' => [
                ['kind' => 'no spaces', 'q' => '无线鼠标', 'caption' => '`无线鼠标` finds the wireless mouse; `无线` alone finds every wireless product.'],
                ['kind' => 'inside a word', 'q' => '电钻', 'caption' => '`电钻` finds `无线电钻`: a word inside an unspaced run is found without a segmenter.'],
                ['kind' => 'Latin and Chinese', 'q' => 'USB 集线器', 'caption' => '`USB 集线器` mixes a Latin word and Chinese.'],
                ['kind' => 'full-width', 'q' => 'ＬＥＤ台灯', 'caption' => '`ＬＥＤ台灯` with full-width letters finds `LED台灯`.'],
                ['kind' => 'synonym', 'q' => '滑鼠', 'caption' => '`滑鼠` (the traditional-script word) finds `鼠标` through a synonym group: simplified and traditional are not folded.'],
                ['kind' => 'typo', 'q' => '蓝牙音响', 'caption' => '`蓝牙音响` (one character differs) still finds `蓝牙音箱`.'],
                ['kind' => 'meaning: not matched', 'q' => Examples::CJK_LIMITS['zh']['a meaning, not the characters'], 'caption' => '`点击设备` (a pointing device) means a mouse, but shares no characters with any product: a search matches characters, not meaning.'],
                ['kind' => 'no word boundary: not matched', 'q' => Examples::CJK_LIMITS['zh']['a known word glued to another'], 'caption' => '`光电鼠标` (an optical mouse) holds the known word `鼠标`, but the run is not cut into words, so `光电` has to be there too.'],
            ],
        ],
        'ko' => [
            'name' => 'Korean', 'native' => '한국어', 'index' => 'lang_ko', 'config' => 'fuzzphony.fuzzphony_simple', 'builtin' => 'simple', 'cjk' => true,
            'presets' => [
                ['kind' => 'words', 'q' => '무선 마우스', 'caption' => '`무선 마우스` finds the wireless mouse; Hangul keeps its spaces.'],
                ['kind' => 'spaces', 'q' => '무선마우스', 'caption' => '`무선마우스` without the space is not the same tokens as `무선 마우스` (Hangul keeps its spaces): typo tolerance finds it.'],
                ['kind' => 'particle', 'q' => '마우스를', 'caption' => '`마우스를` carries the object particle `를`; no exact hit, typo tolerance still finds the mouse.'],
                ['kind' => 'part of a word', 'q' => '마우', 'caption' => '`마우` finds `마우스`: every two letters of a word are a token.'],
                ['kind' => 'Latin and Korean', 'q' => 'USB 허브', 'caption' => '`USB 허브` mixes a Latin word and Korean.'],
                ['kind' => 'full-width', 'q' => 'ＬＥＤ 전구', 'caption' => '`ＬＥＤ 전구` with full-width letters finds `LED 전구`.'],
                ['kind' => 'synonym', 'q' => '헤드셋', 'caption' => '`헤드셋` finds `헤드폰` through a synonym group.'],
                ['kind' => 'typo', 'q' => '블루투즈 스피커', 'caption' => '`블루투즈` (a letter off) still finds `블루투스`.'],
                ['kind' => 'meaning: not matched', 'q' => Examples::CJK_LIMITS['ko']['a meaning, not the characters'], 'caption' => '`포인팅 장치` (a pointing device) means a mouse, but shares no letters with any product: a search matches characters, not meaning.'],
            ],
        ],
    ];

    /** Token types of ts_debug that are words (compounds are shown by their parts). */
    private const array WORD_TOKENS = ['asciiword', 'word', 'numword', 'hword_part', 'hword_asciipart', 'hword_numpart'];

    public function __construct(private Connection $connection) {}

    /**
     * What happens to every word of $text: the lexeme the index stores for it, what accent folding changed and
     * how many products of this language contain the word (exactly, without typo tolerance).
     *
     * @param array{config: string, builtin: string} $language
     *
     * @return list<array{token: string, folded: string, lexeme: ?string, plainLexeme: ?string, docs: int}>
     */
    public function analyse(string $code, array $language, string $text): array
    {
        if ($language['cjk'] ?? false) {
            return $this->analyseCjk($code, $text);
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT d.token,
                    unaccent(d.token) AS folded,
                    (tsvector_to_array(to_tsvector(CAST(:config AS regconfig), d.token)))[1] AS lexeme,
                    (tsvector_to_array(to_tsvector(CAST(:builtin AS regconfig), d.token)))[1] AS plain_lexeme,
                    CASE WHEN numnode(plainto_tsquery(CAST(:config AS regconfig), d.token)) = 0 THEN 0 ELSE (
                        SELECT count(*) FROM lang_product p
                        WHERE p.lang = :lang
                          AND to_tsvector(CAST(:config AS regconfig), p.name || \' \' || p.description || \' \' || p.category)
                              @@ plainto_tsquery(CAST(:config AS regconfig), d.token)
                    ) END AS docs
             FROM ts_debug(CAST(:config AS regconfig), :text) d
             WHERE d.alias IN (:aliases)
             LIMIT 16',
            ['config' => $language['config'], 'builtin' => $language['builtin'], 'lang' => $code, 'text' => $text, 'aliases' => self::WORD_TOKENS],
            ['aliases' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): array => [
            'token' => (string) $row['token'],
            'folded' => (string) $row['folded'],
            'lexeme' => $row['lexeme'] === null ? null : (string) $row['lexeme'],
            'plainLexeme' => $row['plain_lexeme'] === null ? null : (string) $row['plain_lexeme'],
            'docs' => (int) $row['docs'],
        ], $rows);
    }

    /**
     * The cjk analyzer's view of a text: every word between spaces, folded (width forms, hiragana to katakana), and cut into the
     * two-character tokens the index stores (the library's own SQL functions, in its schema `fuzzphony`). `docs` counts the products that
     * contain every token of the word, wherever it is, which is what an exact search needs (the real search also wants them in order).
     *
     * @return list<array{token: string, folded: string, lexeme: ?string, plainLexeme: ?string, docs: int}>
     */
    private function analyseCjk(string $code, string $text): array
    {
        $split = static fn (string $expr): string => "string_to_array(btrim(regexp_replace(lower(fuzzphony.fuzzphony_cjk_tokens($expr)), '\s+', ' ', 'g')), ' ')";
        $rows = $this->connection->fetchAllAssociative(
            "WITH w AS (
                 SELECT word.word, fuzzphony.fuzzphony_cjk_fold(word.word) AS folded, {$split('word.word')} AS tokens
                 FROM unnest(regexp_split_to_array(btrim(:text), '\s+')) WITH ORDINALITY AS word(word, n)
                 WHERE word.word <> ''
                 ORDER BY word.n
                 LIMIT 16
             )
             SELECT w.word, w.folded, array_to_string(w.tokens, ' ') AS tokens,
                    (SELECT count(*) FROM lang_product p
                     WHERE p.lang = :lang
                       AND {$split("fuzzphony.fuzzphony_cjk_fold(p.name || ' ' || p.description || ' ' || p.category)")} @> w.tokens) AS docs
             FROM w",
            ['text' => $text, 'lang' => $code],
        );

        return array_map(static fn (array $row): array => [
            'token' => (string) $row['word'],
            'folded' => (string) $row['folded'],
            'lexeme' => (string) $row['tokens'],
            'plainLexeme' => null,
            'docs' => (int) $row['docs'],
        ], $rows);
    }

    /**
     * The naive search for comparison: every word, in order, as a substring of the name, description or category.
     *
     * @return list<int>
     */
    public function ilikeIds(string $code, string $text): array
    {
        $pattern = '%' . implode('%', preg_split('/\s+/', trim(addcslashes($text, '%_\\'))) ?: []) . '%';

        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT id FROM lang_product
             WHERE lang = :lang AND (name ILIKE :q OR description ILIKE :q OR category ILIKE :q)
             ORDER BY id',
            ['lang' => $code, 'q' => $pattern],
        ));
    }

    /** @return array<int, array{id: int, name: string, description: string, category: string}> the whole catalogue of one language */
    public function products(string $code): array
    {
        /** @var list<array{id: int, name: string, description: string, category: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, name, description, category FROM lang_product WHERE lang = :lang ORDER BY category, name',
            ['lang' => $code],
        );

        return array_column($rows, null, 'id');
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array<int, array{id: int, name: string, description: string, category: string}> only the named products of one language
     */
    public function productsByIds(string $code, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var list<array{id: int, name: string, description: string, category: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, name, description, category FROM lang_product WHERE lang = :lang AND id IN (:ids)',
            ['lang' => $code, 'ids' => array_map('intval', $ids)],
            ['ids' => ArrayParameterType::INTEGER],
        );

        return array_column($rows, null, 'id');
    }
}
