<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Parse\PersonNameParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersonNameTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>, list<string>, list<string>, list<string>, bool}> raw, family, given, husband, birth, married */
    public static function huParses(): iterable
    {
        yield 'plain' => ['Kovács János', ['kovacs'], ['janos'], [], [], false];
        yield 'single token is a family name' => ['Kovács', ['kovacs'], [], [], [], false];
        yield 'two given names' => ['Nagy Éva Mária', ['nagy'], ['eva', 'maria'], [], [], false];
        yield 'title' => ['Dr. Kovács János', ['kovacs'], ['janos'], [], [], false];
        yield 'ifj. generation marker' => ['ifj. Kovács János', ['kovacs'], ['janos'], [], [], false];
        yield 'id. at the end' => ['Kovács János id.', ['kovacs'], ['janos'], [], [], false];
        yield 'hyphenated double family name' => ['Nagy-Kovács Éva', ['nagy', 'kovacs'], ['eva'], [], [], false];
        yield 'married family only' => ['Kovácsné', ['kovacs'], [], [], [], true];
        yield 'married family and given' => ['Kovácsné Éva', ['kovacs'], ['eva'], [], [], true];
        yield 'married plus birth name' => ['Kovácsné Nagy Éva', ['kovacs', 'nagy'], ['eva'], [], ['nagy', 'eva'], true];
        yield 'husbands full name' => ['Kovács Jánosné', ['kovacs'], [], ['kovacs', 'janos'], [], true];
        yield 'husbands name plus birth name' => ['Kovács Jánosné Nagy Éva', ['kovacs', 'nagy'], ['eva'], ['kovacs', 'janos'], ['nagy', 'eva'], true];
        yield 'dr and married' => ['Dr. Kovácsné Nagy Éva', ['kovacs', 'nagy'], ['eva'], [], ['nagy', 'eva'], true];
        yield 'short ne words are not married forms' => ['Bene Anna', ['bene'], ['anna'], [], [], false];
        yield 'comma form' => ['Kovács, János', ['kovacs'], ['janos'], [], [], false];
        yield 'quoted nickname is not a token' => ['Kovács "Jancsi" János', ['kovacs'], ['janos'], [], [], false];
        yield 'empty' => ['', [], [], [], [], false];
        yield 'only a title' => ['Dr.', [], [], [], [], false];
    }

    /**
     * @param list<string> $family
     * @param list<string> $given
     * @param list<string> $husband
     * @param list<string> $birth
     */
    #[DataProvider('huParses')]
    public function testHungarianParsing(string $raw, array $family, array $given, array $husband, array $birth, bool $married): void
    {
        $name = (new PersonNameParser(PackLoader::load(['hu'])))->parse($raw);

        self::assertSame($family, $name->family, 'family');
        self::assertSame($given, $name->given, 'given');
        self::assertSame($husband, $name->husband, 'husband');
        self::assertSame($birth, $name->birth, 'birth');
        self::assertSame($married, $name->married, 'married');
    }

    public function testHungarianMarkersAndNicknames(): void
    {
        $parser = new PersonNameParser(PackLoader::load(['hu']));

        $junior = $parser->parse('ifj. Dr. Kovács János');
        self::assertSame('ifj', $junior->generation);
        self::assertSame(['ifj', 'dr'], $junior->titles);
        self::assertSame(['kovacs', 'janos'], $junior->tokens);
        self::assertSame('id', $parser->parse('Kovács János id.')->generation);
        self::assertSame(['jancsi'], $parser->parse('Kovács "Jancsi" János')->nicknames);
        self::assertSame(['bob'], (new PersonNameParser(PackLoader::load(['en'])))->parse('Robert (Bob) Smith')->nicknames);
        self::assertTrue($parser->parse('')->isEmpty());
    }

    /** @return iterable<string, array{string, list<string>, list<string>, ?string}> raw, family, given, generation */
    public static function enParses(): iterable
    {
        yield 'plain' => ['John Smith', ['smith'], ['john'], null];
        yield 'middle names' => ['John Michael Smith', ['smith'], ['john', 'michael'], null];
        yield 'title and suffix' => ['Dr. John Smith Jr.', ['smith'], ['john'], 'jr'];
        yield 'roman suffix' => ['John Smith III', ['smith'], ['john'], 'iii'];
        yield 'quoted nickname' => ['Robert "Bob" Smith', ['smith'], ['robert'], null];
        yield 'bracketed nickname' => ['Robert (Bob) Smith', ['smith'], ['robert'], null];
        yield 'single quoted nickname' => ["Robert 'Bob' Smith", ['smith'], ['robert'], null];
        yield 'curly quoted nickname' => ["Robert \u{201C}Bob\u{201D} Smith", ['smith'], ['robert'], null];
        yield 'surname first with comma' => ['Smith, John', ['smith'], ['john'], null];
        yield 'hyphenated surname' => ['Mary Smith-Jones', ['smith', 'jones'], ['mary'], null];
        yield 'mrs' => ['Mrs. Mary Smith', ['smith'], ['mary'], null];
        yield 'ne ending is not a marriage in en' => ['Simone Jayne', ['jayne'], ['simone'], null];
    }

    /**
     * @param list<string> $family
     * @param list<string> $given
     */
    #[DataProvider('enParses')]
    public function testEnglishParsing(string $raw, array $family, array $given, ?string $generation): void
    {
        $name = (new PersonNameParser(PackLoader::load(['en'])))->parse($raw);

        self::assertSame($family, $name->family);
        self::assertSame($given, $name->given);
        self::assertSame($generation, $name->generation);
        self::assertFalse($name->married);
    }

    public function testVariantsGiveBothOrdersOnlyWhenTheyDiffer(): void
    {
        $parser = new PersonNameParser(PackLoader::load(['hu']));

        self::assertCount(2, $parser->variants('Kovács János'));
        self::assertCount(1, $parser->variants('Kovács'));
        $swapped = $parser->variants('Kovács János')[1];
        self::assertSame(['janos'], $swapped->family);
        self::assertSame(['kovacs'], $swapped->given);
        self::assertCount(2, (new PersonNameParser(PackLoader::load(['en'])))->variants('John Smith'));
    }

    /** @return iterable<string, array{list<string>, ?string, ?string, ?string, string, ?string}> locales, probe, candidate, alt, level, note */
    public static function comparisons(): iterable
    {
        yield 'exact' => [['hu'], 'Kovács János', 'Kovács János', null, 'exact', null];
        yield 'exact ignores accents and case' => [['hu'], 'KOVACS JANOS', 'Kovács János', null, 'exact', null];
        yield 'exact ignores ifj and dr' => [['hu'], 'ifj. Dr. Kovács János', 'Kovács János', null, 'exact', null];
        yield 'order swapped' => [['hu'], 'Kovács János', 'János Kovács', null, 'same_tokens', 'other_order'];
        yield 'nickname given' => [['hu'], 'Kovács Pista', 'Kovács István', null, 'nickname', 'nickname'];
        yield 'nickname plus order' => [['hu'], 'Pista Kovács', 'Kovács István', null, 'nickname', 'nickname'];
        yield 'en nickname bob robert' => [['en'], 'Bob Smith', 'Robert Smith', null, 'nickname', 'nickname'];
        yield 'en nickname bill william' => [['en'], 'Bill Jones', 'William Jones', null, 'nickname', 'nickname'];
        yield 'en quoted nickname stored as a token' => [['en'], 'Robert Smith', 'Robert Bob Smith', null, 'nickname', 'nickname'];
        yield 'family exact, given typo' => [['hu'], 'Kovács János', 'Kovács János', null, 'exact', null];
        yield 'family exact given close' => [['hu'], 'Szabó Krisztina', 'Szabó Kristina', null, 'family_given_close', null];
        yield 'extra middle name' => [['hu'], 'Nagy Éva', 'Nagy Éva Mária', null, 'family_given_close', null];
        yield 'both close' => [['hu'], 'Szabóo Krisztina', 'Szabó Kristina', null, 'close', null];
        yield 'family only' => [['hu'], 'Kovács János', 'Kovács Péter', null, 'family_only', null];
        yield 'family alone vs full' => [['hu'], 'Kovács', 'Kovács János', null, 'family_only', null];
        yield 'similar overall' => [['hu'], 'Kovacs Janos', 'Kovach Janas', null, 'similar', null];
        yield 'disagree' => [['hu'], 'Kovács János', 'Tóth Péter', null, 'disagree', null];
        yield 'married form vs birth name as main value' => [['hu'], 'Kovácsné Nagy Éva', 'Nagy Éva', null, 'via_birth_name', 'married_name'];
        yield 'via birth name in other field' => [['hu'], 'Kovácsné Nagy Éva', 'Kovács Péterné', 'Nagy Éva', 'via_birth_name', 'married_name'];
        yield 'candidate holds the married form' => [['hu'], 'Nagy Éva', 'Kovácsné Nagy Éva', 'Kovácsné Nagy Éva', 'via_birth_name', 'married_name'];
        yield 'candidate husbands form carries the birth name' => [['hu'], 'Nagy Éva', 'Kovács Jánosné Nagy Éva', null, 'via_birth_name', 'married_name'];
        yield 'via from candidate alt only' => [['hu'], 'Kovácsné Nagy Éva', null, 'Nagy Éva', 'via_birth_name', 'married_name'];
        yield 'unrelated alt does not hide the via level' => [['hu'], 'Nagy Éva', 'Kovácsné Nagy Éva', 'Tóth Péter', 'via_birth_name', 'married_name'];
        yield 'husbands form against the reordered birth name' => [['hu'], 'Kovács Jánosné Nagy Éva', 'Éva Nagy', 'Tóth Éva', 'via_birth_name', 'married_name'];
        yield 'en comma order is a reorder' => [['en'], 'Smith, John', 'John Smith', null, 'same_tokens', 'other_order'];
        yield 'en title suffix ignored' => [['en'], 'Dr. John Smith Jr.', 'John Smith', null, 'exact', null];
        yield 'multi locale' => [['hu', 'en'], 'Bob Kovács', 'Robert Kovács', null, 'nickname', 'nickname'];
        yield 'missing probe' => [['hu'], null, 'Kovács János', null, 'missing', null];
        yield 'blank probe' => [['hu'], ' . ', 'Kovács János', null, 'missing', null];
        yield 'missing candidate' => [['hu'], 'Kovács János', null, null, 'missing', null];
        yield 'missing candidate and alt blank' => [['hu'], 'Kovács János', '', '', 'missing', null];
    }

    /** @param list<string> $locales */
    #[DataProvider('comparisons')]
    public function testComparatorLevels(array $locales, ?string $probe, ?string $candidate, ?string $alt, string $level, ?string $note): void
    {
        $result = (new PersonNameComparator(PackLoader::load($locales)))->compare($probe, $candidate, $alt);

        self::assertSame($level, $result->level);
        self::assertSame($note, $result->note);
    }

    public function testNonStringValuesAreMissing(): void
    {
        $comparator = new PersonNameComparator(PackLoader::load(['hu']));

        self::assertTrue($comparator->compare(new \DateTimeImmutable('2000-01-01'), 'Kovács János')->isMissing());
    }

    public function testSimilarityIsReported(): void
    {
        $comparator = new PersonNameComparator(PackLoader::load(['hu']));

        self::assertSame(1.0, $comparator->compare('Kovács János', 'Kovács János')->similarity);
        $close = $comparator->compare('Szabó Krisztina', 'Szabó Kristina')->similarity;
        self::assertNotNull($close);
        self::assertGreaterThan(0.9, $close);
        self::assertLessThan(1.0, $close);
    }
}
