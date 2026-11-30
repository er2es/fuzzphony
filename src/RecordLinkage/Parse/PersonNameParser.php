<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Parse;

use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Text\Normalizer;

/**
 * @internal Splits a written person name into family and given names using a locale pack: titles, generation markers
 * (ifj./id./Jr/Sr), quoted nicknames, "Family, Given", hyphenated double family names and the Hungarian married forms
 * (Kovácsné, Kovács Jánosné, Kovácsné Nagy Éva, Kovács Jánosné Nagy Éva).
 */
final class PersonNameParser
{
    private const array GENERATION = ['ifj', 'id', 'jr', 'sr', 'ii', 'iii', 'iv'];

    public function __construct(private readonly LocalePack $pack) {}

    /**
     * Both reading orders of an ambiguous name (the stored order is unknown). A comma form and a married form read one way only.
     *
     * @return list<PersonName>
     */
    public function variants(string $raw): array
    {
        $read = $this->read($raw);
        if ($read instanceof PersonName) {
            return [$read];
        }
        $first = $this->ordered($read, $this->pack->nameOrder);
        $other = $this->ordered($read, $this->pack->nameOrder === 'family_given' ? 'given_family' : 'family_given');

        return $first->family === $other->family && $first->given === $other->given ? [$first] : [$first, $other];
    }

    public function parse(string $raw, ?string $order = null): PersonName
    {
        $read = $this->read($raw);

        return $read instanceof PersonName ? $read : $this->ordered($read, $order ?? $this->pack->nameOrder);
    }

    /**
     * Everything of a name that does not depend on the reading order (read once for both variants): the name itself when it reads one
     * way only (a comma form, a married form, at most one word), else its tokens and words for ordered().
     *
     * @return PersonName|array{list<string>, list<list<string>>, ?string, list<string>, list<string>} tokens, words, generation, titles, nicknames
     */
    private function read(string $raw): PersonName|array
    {
        [$raw, $nicknames] = $this->takeNicknames($raw);
        $titles = [];
        $generation = null;
        if (str_contains($raw, ',')) {
            [$before, $after] = explode(',', $raw, 2);
            $family = $this->clean($before, $titles, $generation);
            $given = $this->clean($after, $titles, $generation);

            return new PersonName([...$family, ...$given], $family, $given, [], [], false, $generation, $titles, $nicknames);
        }
        $words = [];
        $split = preg_split('/\s+/u', trim($raw));
        foreach ($split === false ? [] : $split as $word) {
            $parts = $this->clean($word, $titles, $generation);
            if ($parts !== []) {
                $words[] = $parts;
            }
        }
        // a suffix (Jr, Sr, II) only counts at the end
        $tokens = array_merge([], ...$words);
        while ($tokens !== [] && in_array($last = $tokens[count($tokens) - 1], $this->pack->suffixes, true)) {
            $generation = $last;
            array_pop($tokens);
            array_pop($words);
        }
        $married = $this->married($tokens, $titles, $generation, $nicknames);
        if ($married !== null) {
            return $married;
        }
        $n = count($words);
        if ($n === 0) {
            return new PersonName([], [], [], [], [], false, $generation, $titles, $nicknames);
        }
        if ($n === 1) {
            return new PersonName($tokens, $words[0], [], [], [], false, $generation, $titles, $nicknames);
        }

        return [$tokens, $words, $generation, $titles, $nicknames];
    }

    /** @param array{list<string>, list<list<string>>, ?string, list<string>, list<string>} $read */
    private function ordered(array $read, string $order): PersonName
    {
        [$tokens, $words, $generation, $titles, $nicknames] = $read;
        $n = count($words);
        $familyFirst = $order === 'family_given';
        $family = $familyFirst ? $words[0] : $words[$n - 1];
        $given = array_merge(...array_slice($words, $familyFirst ? 1 : 0, $n - 1));

        return new PersonName($tokens, $family, $given, [], [], false, $generation, $titles, $nicknames);
    }

    /**
     * @param list<string> $titles
     * @return list<string> the tokens of one word, titles and generation markers moved out
     */
    private function clean(string $text, array &$titles, ?string &$generation): array
    {
        $out = [];
        foreach (Normalizer::tokens($text) as $token) {
            if (in_array($token, $this->pack->titles, true)) {
                $titles[] = $token;
                if (in_array($token, self::GENERATION, true)) {
                    $generation = $token;
                }
            } else {
                $out[] = $token;
            }
        }

        return $out;
    }

    /** @return array{string, list<string>} */
    private function takeNicknames(string $raw): array
    {
        $nicknames = [];
        if (strpbrk($raw, "\"('") === false && !str_contains($raw, "\u{201C}") && mb_check_encoding($raw, 'UTF-8')) {
            return [$raw, $nicknames]; // no quote or bracket: nothing to take (the common case; invalid UTF-8 still fails the regex as before)
        }
        $raw = (string) preg_replace_callback('/(?:"([^"]+)"|\x{201C}([^\x{201D}]+)\x{201D}|\(([^)]+)\)|(?<=\s)\'([^\']+)\'(?=\s|$))/u', static function (array $m) use (&$nicknames): string {
            foreach (Normalizer::tokens(implode(' ', array_slice($m, 1))) as $token) {
                $nicknames[] = $token;
            }

            return ' ';
        }, $raw);

        return [$raw, $nicknames];
    }

    /**
     * @param list<string> $tokens
     * @param list<string> $titles
     * @param list<string> $nicknames
     */
    private function married(array $tokens, array $titles, ?string $generation, array $nicknames): ?PersonName
    {
        $suffix = $this->pack->marriedSuffix;
        if ($suffix === null) {
            return null;
        }
        $length = strlen($suffix);
        foreach ($tokens as $at => $token) {
            if (strlen($token) < $length + 3 || !str_ends_with($token, $suffix)) {
                continue;
            }
            $stem = substr($token, 0, -$length);
            $rest = array_slice($tokens, $at + 1);
            $husband = [];
            if ($at === 0) {
                $family = [$stem];
            } else {
                $husband = [...array_slice($tokens, 0, $at), $stem];
                $family = [$husband[0]];
            }
            $birth = [];
            $given = $rest;
            if (count($rest) >= 2) {
                $birth = $rest;
                $family[] = $rest[0];
                $given = array_slice($rest, 1);
            }

            return new PersonName($tokens, $family, $given, $husband, $birth, true, $generation, $titles, $nicknames);
        }

        return null;
    }
}
