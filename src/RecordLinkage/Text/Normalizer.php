<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Text;

/**
 * @internal PHP twin of the SQL normaliser behind the sidecar's `z_` columns:
 * `btrim(regexp_replace(lower(unaccent(x)), '[^[:alnum:]]+', ' ', 'g'))`.
 *
 * Pure and static, so a differential test can feed the same strings to both sides (PHP == SQL). The accent table is the
 * part of PostgreSQL's unaccent rules that matters for Latin text (Latin-1, Latin Extended-A/B, ligatures); other scripts
 * pass through as letters.
 */
final class Normalizer
{
    /** accent-carrying letters per base letter (the relevant part of PostgreSQL's unaccent rules) */
    private const array GROUPS = [
        'a' => 'àáâãäåāăąǎǻ', 'A' => 'ÀÁÂÃÄÅĀĂĄǍǺ', 'c' => 'çćĉċč', 'C' => 'ÇĆĈĊČ', 'd' => 'ďđð', 'D' => 'ĎĐÐ',
        'e' => 'èéêëēĕėęě', 'E' => 'ÈÉÊËĒĔĖĘĚ', 'g' => 'ĝğġģ', 'G' => 'ĜĞĠĢ', 'h' => 'ĥħ', 'H' => 'ĤĦ',
        'i' => 'ìíîïĩīĭįıǐ', 'I' => 'ÌÍÎÏĨĪĬĮİǏ', 'j' => 'ĵ', 'J' => 'Ĵ', 'k' => 'ķ', 'K' => 'Ķ',
        'l' => 'ĺļľŀł', 'L' => 'ĹĻĽĿŁ', 'n' => 'ñńņňŉ', 'N' => 'ÑŃŅŇ',
        'o' => 'òóôõöøōŏőơǒǿ', 'O' => 'ÒÓÔÕÖØŌŎŐƠǑǾ', 'r' => 'ŕŗř', 'R' => 'ŔŖŘ', 's' => 'śŝşšș', 'S' => 'ŚŜŞŠȘ',
        't' => 'ţťŧț', 'T' => 'ŢŤŦȚ', 'u' => 'ùúûüũūŭůűųưǔ', 'U' => 'ÙÚÛÜŨŪŬŮŰŲƯǓ', 'w' => 'ŵ', 'W' => 'Ŵ',
        'α' => 'ά', 'Α' => 'Ά', 'ε' => 'έ', 'Ε' => 'Έ', 'η' => 'ή', 'Η' => 'Ή', 'ι' => 'ίϊΐ', 'Ι' => 'ΊΪ',
        'ο' => 'ό', 'Ο' => 'Ό', 'υ' => 'ύϋΰ', 'Υ' => 'ΎΫ', 'ω' => 'ώ', 'Ω' => 'Ώ',
        'y' => 'ýÿŷ', 'Y' => 'ÝŶŸ', 'z' => 'źżž', 'Z' => 'ŹŻŽ',
    ];

    /** @var array<string, string>|null */
    private static ?array $map = null;

    public static function normalize(string $text): string
    {
        $length = strlen($text);
        if ($length > 0 && strspn($text, 'abcdefghijklmnopqrstuvwxyz0123456789 ') === $length && $text[0] !== ' ' && $text[$length - 1] !== ' ' && !str_contains($text, '  ')) {
            return $text; // already normal (the sidecar's z_ columns, a probe token): every step below would leave it as it is
        }
        $text = mb_scrub($text, 'UTF-8');
        $text = mb_strtolower(strtr($text, self::map()), 'UTF-8');
        // combining marks (decomposed accents) are dropped by unaccent, not turned into separators
        $text = (string) preg_replace('/[\x{0300}-\x{036F}]+/u', '', $text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return trim($text, ' ');
    }

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $normal = self::normalize($text);

        return $normal === '' ? [] : explode(' ', $normal);
    }

    /** @return array<string, string> */
    private static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        $map = ['ß' => 'ss', 'ẞ' => 'SS', 'æ' => 'ae', 'Æ' => 'AE', 'œ' => 'oe', 'Œ' => 'OE', 'þ' => 'th', 'Þ' => 'TH',
            'ĳ' => 'ij', 'Ĳ' => 'IJ', '²' => '2', '³' => '3', '¹' => '1'];
        foreach (self::GROUPS as $plain => $accented) {
            foreach (mb_str_split($accented) as $char) {
                $map[$char] = $plain;
            }
        }

        return self::$map = $map;
    }
}
