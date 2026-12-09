<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres;

use Fuzzphony\Core\Text\CjkTokenizer;

/**
 * @internal Highlighting in a field with the cjk analyzer. ts_headline cannot do it: it reads the original text as one long word, and the
 * tsquery holds bigrams. The marks are found in PHP: the folded text is searched for each positive lexeme of the tsquery, and the match
 * is mapped back to the original characters (the fold is applied per character; if that does not give the fold of the whole text, there
 * is no safe mapping and the snippet is returned without marks: never a wrong mark).
 */
final class CjkMarker
{
    /** Characters of context before the first mark, and after it, in a text that is not shown whole. */
    private const int BEFORE = 30;
    private const int AFTER = 90;

    /** @return list<string> the lexemes of the tsquery that are not negated (a prefix lexeme without its star) */
    public static function lexemes(string $tsquery): array
    {
        $tokens = preg_match_all("/'([^']*)'(?::[*A-D]+)?|[()!]/u", $tsquery, $m, PREG_SET_ORDER) !== false ? $m : [];
        $out = [];
        $negatedDepth = null;
        $depth = 0;
        $bang = false;
        foreach ($tokens as $token) {
            $t = $token[0];
            if ($t === '!') {
                $bang = true;

                continue;
            }
            if ($t === '(') {
                ++$depth;
                if ($bang && $negatedDepth === null) {
                    $negatedDepth = $depth;
                }
                $bang = false;

                continue;
            }
            if ($t === ')') {
                if ($negatedDepth === $depth) {
                    $negatedDepth = null;
                }
                --$depth;

                continue;
            }
            $word = $token[1] ?? '';
            if (!$bang && $negatedDepth === null && $word !== '') {
                $out[] = $word;
            }
            $bang = false;
        }

        return array_values(array_unique($out));
    }

    /**
     * @param list<string> $lexemes see lexemes()
     *
     * @return string the text (or the part of it around the first mark) with Highlighter::START / STOP around the matches
     */
    public static function mark(string $text, array $lexemes, bool $whole, bool $zh = false): string
    {
        $chars = mb_str_split(mb_scrub($text, 'UTF-8'));
        $folded = [];
        $origin = [];
        foreach ($chars as $i => $char) {
            foreach (mb_str_split(CjkTokenizer::fold($char, $zh)) as $f) {
                $lower = mb_strtolower($f, 'UTF-8');
                $folded[] = mb_strlen($lower, 'UTF-8') === 1 ? $lower : $f;
                $origin[] = $i;
            }
        }
        $marks = array_fill(0, count($chars), false);
        $mapped = implode('', array_map(static fn(string $c): string => CjkTokenizer::fold($c, $zh), $chars)) === CjkTokenizer::fold(implode('', $chars), $zh);
        if ($mapped) {
            $haystack = implode('', $folded);
            $protected = self::protectedChars($chars);
            $byteToChar = [];
            $byte = 0;
            foreach ($folded as $k => $f) {
                $byteToChar[$byte] = $k;
                $byte += strlen($f);
            }
            $run = '/^[' . CjkTokenizer::runClass() . ']$/u';
            foreach ($lexemes as $lexeme) {
                $length = mb_strlen($lexeme, 'UTF-8');
                // a lexeme without a CJK character is a word of the text: it starts at a word boundary (a prefix of a word is fine), never in the middle of one
                $word = $lexeme !== '' && preg_match('/[' . CjkTokenizer::runClass() . ']/u', $lexeme) !== 1;
                $at = 0;
                while ($length > 0 && ($foundByte = strpos($haystack, $lexeme, $at)) !== false) {
                    $at = $foundByte + 1;
                    $found = $byteToChar[$foundByte] ?? null;
                    if ($found === null) {
                        continue;
                    }
                    if ($word && $found > 0 && preg_match('/^[\p{L}\p{N}]$/u', $folded[$found - 1]) === 1 && preg_match($run, $folded[$found - 1]) !== 1) {
                        continue;
                    }
                    for ($k = $found; $k < $found + $length; ++$k) {
                        if ($protected[$origin[$k]] ?? false) {
                            continue 2;
                        }
                    }
                    for ($k = $found; $k < $found + $length; ++$k) {
                        $marks[$origin[$k]] = true;
                    }
                }
            }
        }
        $first = array_search(true, $marks, true);
        $from = 0;
        $to = count($chars);
        if (!$whole || $first === false && $to > 200) {
            $center = $first === false ? 0 : (int) $first;
            $from = max(0, $center - self::BEFORE);
            $to = min($to, $center + self::AFTER);
        }
        $out = $from > 0 ? '… ' : '';
        $open = false;
        for ($i = $from; $i < $to; ++$i) {
            if ($marks[$i] && !$open) {
                $out .= Highlighter::START;
                $open = true;
            } elseif (!$marks[$i] && $open) {
                $out .= Highlighter::STOP;
                $open = false;
            }
            $out .= $chars[$i];
        }
        if ($open) {
            $out .= Highlighter::STOP;
        }

        return $out . ($to < count($chars) ? ' …' : '');
    }

    /**
     * @param list<string> $chars
     *
     * @return array<int, true> the characters inside an HTML tag or entity: a mark there would break the markup
     */
    private static function protectedChars(array $chars): array
    {
        $text = implode('', $chars);
        if (!str_contains($text, '<') && !str_contains($text, '&')) {
            return [];
        }
        $byteToChar = [];
        $byte = 0;
        foreach ($chars as $i => $char) {
            $byteToChar[$byte] = $i;
            $byte += strlen($char);
        }
        $byteToChar[$byte] = count($chars);
        $out = [];
        if (preg_match_all('/<[^>]*>|&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/iu', $text, $m, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($m[0] as [$tag, $offset]) {
                for ($i = $byteToChar[$offset] ?? 0, $end = $byteToChar[$offset + strlen($tag)] ?? 0; $i < $end; ++$i) {
                    $out[$i] = true;
                }
            }
        }

        return $out;
    }
}
