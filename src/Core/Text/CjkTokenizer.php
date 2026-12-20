<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Text;

/**
 * @internal The `cjk` analyzer (experimental): Japanese, Chinese and Korean text written without spaces, as overlapping two-character
 * tokens (bigrams), no word segmentation. PHP twin of the SQL functions `fz_cjk_fold` and `fz_cjk_tokens` (the differential test feeds
 * both the same strings), and the query side's lexer.
 *
 * Fold: NFKC (full-width Latin and digits, half-width katakana, compatibility forms), then hiragana to katakana. Needs ext-intl for the
 * NFKC step; without it a mbstring approximation (width forms only) is used, which can differ from the stored tokens on rare characters.
 *
 * Index text: every run of CJK characters becomes its bigrams plus the last character as a one-character token (so a one-character
 * query finds a character that only ends a word); everything else is left to the text search parser as it is. A space between two
 * Han / kana characters is dropped first (`山田 太郎` is `山田太郎`); Hangul keeps its spaces (they separate words).
 */
final class CjkTokenizer
{
    /** Han, kana (after the fold: katakana), iteration marks. */
    private const string HAN_KANA = '\x{3005}-\x{3007}\x{30A1}-\x{30FA}\x{30FC}-\x{30FF}\x{31F0}-\x{31FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{F900}-\x{FAFF}';

    private const string HANGUL = '\x{1100}-\x{11FF}\x{AC00}-\x{D7A3}';

    /** @var array<int, array<string, string>> the maps of the fold, [0] kana, [1] kana and traditional Han */
    private static array $maps = [];

    /** The characters of a CJK run, as the ranges of a bracket expression (raw characters, for the SQL twin). */
    public static function runClass(): string
    {
        return self::rawClass(self::HAN_KANA . self::HANGUL);
    }

    public static function hanKanaClass(): string
    {
        return self::rawClass(self::HAN_KANA);
    }

    /**
     * The characters the fold replaces and what they become, for translate(): hiragana to katakana, and with $zh traditional Han to simplified.
     *
     * @return array{string, string}
     */
    public static function translatePair(bool $zh = false): array
    {
        $from = '';
        $to = '';
        foreach ([[0x3041, 0x3096, 0x30A1], [0x309D, 0x309E, 0x30FD]] as [$first, $last, $target]) {
            for ($c = $first; $c <= $last; ++$c) {
                $from .= mb_chr($c, 'UTF-8');
                $to .= mb_chr($target + $c - $first, 'UTF-8');
            }
        }

        return $zh ? [$from . TraditionalSimplified::TRADITIONAL, $to . TraditionalSimplified::SIMPLIFIED] : [$from, $to];
    }

    /** @return array<string, string> */
    private static function map(bool $zh): array
    {
        if (!isset(self::$maps[(int) $zh])) {
            [$from, $to] = self::translatePair($zh);
            self::$maps[(int) $zh] = array_combine(mb_str_split($from), mb_str_split($to));
        }

        return self::$maps[(int) $zh];
    }

    /** A Hangul syllable as its conjoining jamo (the typo path compares these: one wrong jamo is a small difference, one wrong syllable a large one). */
    public static function decomposeHangul(string $text): string
    {
        return (string) preg_replace_callback('/[\x{AC00}-\x{D7A3}]/u', static function (array $m): string {
            $index = mb_ord($m[0], 'UTF-8') - 0xAC00;
            $tail = $index % 28;

            return mb_chr(0x1100 + intdiv($index, 588), 'UTF-8') . mb_chr(0x1161 + intdiv($index % 588, 28), 'UTF-8') . ($tail > 0 ? mb_chr(0x11A7 + $tail, 'UTF-8') : '');
        }, $text);
    }

    /** The inverse of decomposeHangul(): lead, vowel and optional tail jamo become a syllable; other characters stay. */
    public static function composeHangul(string $text): string
    {
        return (string) preg_replace_callback('/[\x{1100}-\x{1112}][\x{1161}-\x{1175}][\x{11A8}-\x{11C2}]?/u', static function (array $m): string {
            $chars = mb_str_split($m[0]);
            $lead = mb_ord($chars[0], 'UTF-8') - 0x1100;
            $vowel = mb_ord($chars[1], 'UTF-8') - 0x1161;
            $tail = isset($chars[2]) ? mb_ord($chars[2], 'UTF-8') - 0x11A7 : 0;

            return mb_chr(0xAC00 + ($lead * 21 + $vowel) * 28 + $tail, 'UTF-8');
        }, $text);
    }

    public static function fold(string $text, bool $zh = false): string
    {
        $text = mb_scrub($text, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $normal = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            $text = is_string($normal) ? $normal : $text;
        } else {
            // only reached without ext-intl and without the polyfill
            $text = mb_convert_kana($text, 'KVa', 'UTF-8'); // @codeCoverageIgnore
        }

        return strtr($text, self::map($zh));
    }

    /**
     * A value for record linkage (the `fold: cjk` option of a comparator): folded, and a space between two Han / kana characters
     * dropped, so `山田 太郎` and `山田太郎` are the same text.
     */
    public static function linkageText(string $text, bool $zh = false): string
    {
        $run = self::HAN_KANA . self::HANGUL;
        $folded = self::fold($text, $zh);

        return preg_replace('/([' . $run . '])[ \t\n\r\f\v]+(?=[' . $run . '])/u', '$1', $folded) ?? $folded;
    }

    /** What the SQL function `fz_cjk_tokens` returns for the text: the stored form of a cjk field. */
    public static function indexText(string $text, bool $zh = false): string
    {
        $out = '';
        foreach (self::pieces($text, $zh) as [$isRun, $piece]) {
            if (!$isRun) {
                $out .= $piece;

                continue;
            }
            $chars = mb_str_split($piece);
            $count = count($chars);
            $tokens = [];
            foreach ($chars as $i => $char) {
                $tokens[] = $i < $count - 1 ? $char . $chars[$i + 1] : $char;
            }
            $out .= ' ' . implode(' ', $tokens) . ' ';
        }

        return $out;
    }

    /**
     * The words of a search term: a CJK run of two or more characters is its bigrams, a run of one a single prefix token (it is also the
     * start of bigrams), any other word whole and lower case.
     *
     * @return list<array{string, bool, int}> lexeme, whether it is a prefix, and the distance to the next lexeme in the stored positions
     *                                        (2 after the last bigram of a run: the run's last character is stored behind it)
     */
    public static function queryTokens(string $text, bool $zh = false): array
    {
        $tokens = [];
        foreach (self::pieces($text, $zh) as [$isRun, $piece]) {
            if ($isRun) {
                $chars = mb_str_split($piece);
                $count = count($chars);
                if ($count === 1) {
                    $tokens[] = [$piece, true, 1];

                    continue;
                }
                for ($i = 0; $i < $count - 1; ++$i) {
                    $tokens[] = [$chars[$i] . $chars[$i + 1], false, $i === $count - 2 ? 2 : 1];
                }

                continue;
            }
            $words = preg_split('/[^\p{L}\p{N}]+/u', $piece, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($words !== false ? $words : [] as $word) {
                $tokens[] = [mb_strtolower($word), false, 1];
            }
        }

        return $tokens;
    }

    /** @return list<array{bool, string}> the folded text as alternating runs of CJK characters and other text */
    private static function pieces(string $text, bool $zh): array
    {
        $folded = self::fold($text, $zh);
        $han = self::HAN_KANA;
        $joined = preg_replace('/([' . $han . '])[ \t\n\r\f\v]+(?=[' . $han . '])/u', '$1', $folded) ?? $folded;
        $run = self::HAN_KANA . self::HANGUL;
        $parts = preg_split('/([' . $run . ']+)/u', $joined, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $pieces = [];
        foreach ($parts !== false ? $parts : [] as $part) {
            $pieces[] = [preg_match('/^[' . $run . ']+$/u', $part) === 1, $part];
        }

        return $pieces;
    }

    private static function rawClass(string $escaped): string
    {
        $out = '';
        foreach (explode('\x{', $escaped) as $n => $part) {
            if ($n === 0) {
                continue;
            }
            [$hex, $rest] = explode('}', $part, 2);
            $out .= mb_chr((int) hexdec($hex), 'UTF-8') . $rest;
        }

        return $out;
    }
}
