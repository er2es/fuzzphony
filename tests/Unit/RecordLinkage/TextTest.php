<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Text\Normalizer;
use Fuzzphony\RecordLinkage\Text\Similarity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function normalised(): iterable
    {
        yield 'hungarian accents' => ['Kovács-Nagy Éva Őrjáratú Üveg', 'kovacs nagy eva orjaratu uveg'];
        yield 'double acute and umlaut' => ['ŐŰőűÖÜöü', 'ouououou'];
        yield 'punctuation and spaces collapse' => ["  Bp.,  XI. ker. \t", 'bp xi ker'];
        yield 'underscore is a separator' => ['a_b', 'a b'];
        yield 'digits stay' => ['8-071592-153', '8 071592 153'];
        yield 'sharp s and ligatures' => ['Straße Æsir Œuvre', 'strasse aesir oeuvre'];
        yield 'stroke letters' => ['Łódź Đurđevac Søren', 'lodz durdevac soren'];
        yield 'superscripts' => ['m²', 'm2'];
        yield 'decomposed accent is dropped' => ["Ne\u{0301}meth", 'nemeth'];
        yield 'other scripts pass as letters' => ['Ελένη ИВАН Ώρα', 'ελενη иван ωρα'];
        yield 'empty' => ['', ''];
        yield 'only punctuation' => ['.,-', ''];
        yield 'invalid utf-8 is scrubbed' => ["ab\xFFcd", 'ab cd'];
    }

    #[DataProvider('normalised')]
    public function testNormalizeMatchesTheSqlNormaliserAlphabet(string $raw, string $expected): void
    {
        self::assertSame($expected, Normalizer::normalize($raw));
    }

    public function testNormalizeIsIdempotent(): void
    {
        foreach (['Kovács János', 'O\'Brien-Smith', 'Ünnepi Őszi Tűz'] as $text) {
            self::assertSame(Normalizer::normalize($text), Normalizer::normalize(Normalizer::normalize($text)));
        }
    }

    public function testTheAccentMapIsBuiltOnFirstUse(): void
    {
        // data providers already warmed the cache before coverage started; reset it so the build itself runs inside a test
        (new \ReflectionProperty(Normalizer::class, 'map'))->setValue(null, null);

        self::assertSame('oouu', Normalizer::normalize('őÖűÜ'));
    }

    public function testTokens(): void
    {
        self::assertSame(['kovacs', 'janos'], Normalizer::tokens('Kovács,  János'));
        self::assertSame([], Normalizer::tokens(' .. '));
    }

    /** @return iterable<string, array{string, string, float}> */
    public static function jaroWinklerVectors(): iterable
    {
        // reference values of the original Winkler paper / common test suites
        yield 'martha marhta' => ['MARTHA', 'MARHTA', 0.9611];
        yield 'dixon dicksonx' => ['DIXON', 'DICKSONX', 0.8133];
        yield 'dwayne duane' => ['DWAYNE', 'DUANE', 0.84];
        yield 'crate trace (no prefix)' => ['CRATE', 'TRACE', 0.7333];
        yield 'identical' => ['abc', 'abc', 1.0];
        yield 'both empty' => ['', '', 1.0];
        yield 'one empty' => ['abc', '', 0.0];
        yield 'no common characters' => ['abc', 'xyz', 0.0];
        yield 'below the boost threshold' => ['abcd', 'wxyd', 0.5];
        yield 'multibyte letters' => ['őrs', 'őrs', 1.0];
    }

    #[DataProvider('jaroWinklerVectors')]
    public function testJaroWinklerReferenceVectors(string $a, string $b, float $expected): void
    {
        self::assertEqualsWithDelta($expected, Similarity::jaroWinkler($a, $b), 0.0001);
        self::assertEqualsWithDelta($expected, Similarity::jaroWinkler($b, $a), 0.0001);
    }

    public function testJaroWithoutPrefixBoost(): void
    {
        self::assertEqualsWithDelta(0.9444, Similarity::jaro('MARTHA', 'MARHTA'), 0.0001);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function oneEdit(): iterable
    {
        yield 'equal' => ['abc', 'abc', true];
        yield 'substitution' => ['abc', 'abd', true];
        yield 'substitution first' => ['abc', 'xbc', true];
        yield 'transposition' => ['abcd', 'abdc', true];
        yield 'transposition at start' => ['ab', 'ba', true];
        yield 'insertion at end' => ['abc', 'abcd', true];
        yield 'insertion in middle' => ['abc', 'axbc', true];
        yield 'deletion in middle' => ['axbc', 'abc', true];
        yield 'two substitutions' => ['abc', 'xyc', false];
        yield 'two edits one transposition' => ['abcd', 'badc', false];
        yield 'length differs by two' => ['abc', 'abcde', false];
        yield 'non adjacent swap' => ['abc', 'cba', false];
        yield 'insert plus substitution' => ['abc', 'axbd', false];
        yield 'different lengths wrong tail' => ['axbc', 'abd', false];
    }

    #[DataProvider('oneEdit')]
    public function testWithinOneEdit(string $a, string $b, bool $expected): void
    {
        self::assertSame($expected, Similarity::withinOneEdit($a, $b));
        self::assertSame($expected, Similarity::withinOneEdit($b, $a));
    }

    public function testJaccard(): void
    {
        self::assertSame(1.0, Similarity::jaccard([], []));
        self::assertSame(1.0, Similarity::jaccard(['a', 'b'], ['b', 'a']));
        self::assertEqualsWithDelta(0.6667, Similarity::jaccard(['a', 'b'], ['b', 'c', 'a', 'a']), 0.001);
        self::assertSame(0.0, Similarity::jaccard(['a'], ['b']));
    }
}
