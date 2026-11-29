<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\RecordLinkage\Compare\CompanyNameComparator;
use Fuzzphony\RecordLinkage\Compare\Comparator;
use Fuzzphony\RecordLinkage\Compare\DateComparator;
use Fuzzphony\RecordLinkage\Compare\ExactComparator;
use Fuzzphony\RecordLinkage\Compare\IdentifierComparator;
use Fuzzphony\RecordLinkage\Compare\IdSchemes;
use Fuzzphony\RecordLinkage\Compare\PersonNameComparator;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Compare\StringComparator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Parse\DateParser;
use Fuzzphony\RecordLinkage\Parse\PlaceParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComparatorsTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, ?string, string, ?string}> locale, probe, candidate, level, note */
    public static function companies(): iterable
    {
        yield 'same core and form' => ['hu', 'Példa Kft.', 'PELDA KFT', 'core_same_form', null];
        yield 'dotted abbreviation' => ['hu', 'Példa K.f.t.', 'Példa Kft', 'core_same_form', null];
        yield 'long form spelled out' => ['hu', 'Példa Korlátolt Felelősségű Társaság', 'Példa Kft.', 'core_same_form', null];
        yield 'nonprofit kft is one form' => ['hu', 'Példa Nonprofit Kft.', 'Példa Nonprofit Kft', 'core_same_form', null];
        yield 'es and ampersand unified' => ['hu', 'Kovács és Társa Bt.', 'Kovács & Társa Bt.', 'core_same_form', null];
        yield 'form differs' => ['hu', 'Példa Kft.', 'Példa Zrt.', 'core_form_differs', 'legal_form_differs'];
        yield 'form dropped' => ['hu', 'Példa', 'Példa Kft.', 'core_form_differs', 'legal_form_differs'];
        yield 'en form dropped' => ['en', 'Acme Ltd', 'Acme', 'core_form_differs', 'legal_form_differs'];
        yield 'en limited vs ltd' => ['en', 'Acme Limited', 'ACME LTD.', 'core_same_form', null];
        yield 'en stop word the' => ['en', 'The Acme Inc', 'Acme, Inc.', 'core_same_form', null];
        yield 'token set reordered' => ['en', 'Smith and Sons Ltd', 'Sons Smith Ltd', 'token_set', null];
        yield 'close spelling' => ['hu', 'Magyar Kereskedelmi Bank', 'Magyar Kereskedelmi Bnak', 'close', null];
        yield 'disagree' => ['hu', 'Példa Kft.', 'Minta Zrt.', 'disagree', null];
        yield 'only a form' => ['hu', 'Kft.', 'Példa Kft.', 'missing', null];
        yield 'missing probe' => ['hu', null, 'Példa Kft.', 'missing', null];
        yield 'missing candidate' => ['hu', 'Példa Kft.', null, 'missing', null];
    }

    #[DataProvider('companies')]
    public function testCompanyName(string $locale, ?string $probe, ?string $candidate, string $level, ?string $note): void
    {
        $result = (new CompanyNameComparator(PackLoader::load([$locale])))->compare($probe, $candidate);

        self::assertSame($level, $result->level);
        self::assertSame($note, $result->note);
    }

    /** @return iterable<string, array{string, ?string, ?string, string}> */
    public static function places(): iterable
    {
        yield 'exact' => ['hu', 'Szeged', 'szeged', 'exact'];
        yield 'alias bp' => ['hu', 'Bp.', 'Budapest', 'exact'];
        yield 'district suffix with alias' => ['hu', 'Budapest XI. ker.', 'Budapest', 'exact'];
        yield 'district suffix without alias' => ['hu', 'Szeged II. kerület', 'Szeged', 'exact'];
        yield 'ker alone' => ['hu', 'Szeged ker.', 'Szeged', 'exact'];
        yield 'abbreviated ny haza' => ['hu', 'Ny.háza', 'Nyíregyháza', 'exact'];
        yield 'en nyc' => ['en', 'NYC', 'New York', 'exact'];
        yield 'close' => ['hu', 'Debrecen', 'Debrecne', 'close'];
        yield 'same region' => ['hu', 'Szeged', 'Hódmezővásárhely', 'same_region'];
        yield 'disagree' => ['hu', 'Szeged', 'Pécs', 'disagree'];
        yield 'unknown regions disagree' => ['hu', 'Alsóbelsőfalva', 'Pécs', 'disagree'];
        yield 'empty' => ['hu', '', 'Szeged', 'missing'];
        yield 'null candidate' => ['hu', 'Szeged', null, 'missing'];
        yield 'null probe' => ['hu', null, 'Szeged', 'missing'];
    }

    #[DataProvider('places')]
    public function testPlace(string $locale, ?string $probe, ?string $candidate, string $level): void
    {
        self::assertSame($level, (new PlaceComparator(PackLoader::load([$locale])))->compare($probe, $candidate)->level);
    }

    public function testPlaceParserAndRegion(): void
    {
        $parser = new PlaceParser(PackLoader::load(['hu']));

        self::assertSame('ker', $parser->parse('ker.'));
        self::assertSame('szeged', $parser->parse('Szeged II. ker.'));
        self::assertSame('csongrad', $parser->region('szeged'));
        self::assertNull($parser->region('nowhere'));
    }

    /** @return iterable<string, array{string, string, string}> raw, locale order, Y-n-j or ''=null */
    public static function dates(): iterable
    {
        yield 'iso' => ['1975-03-12', 'hu', '1975-3-12'];
        yield 'dotted hu' => ['1975.03.12.', 'hu', '1975-3-12'];
        yield 'slashed ymd' => ['1975/03/12', 'hu', '1975-3-12'];
        yield 'dmy slashes (en-GB)' => ['12/03/1975', 'en', '1975-3-12'];
        yield 'dmy dotted' => ['12.03.1975', 'hu', '1975-3-12'];
        yield 'year only' => ['1975', 'hu', '1975-?-?'];
        yield 'year month' => ['1975-03', 'hu', '1975-3-?'];
        yield 'impossible day' => ['1975-02-30', 'hu', ''];
        yield 'impossible month' => ['1975-13', 'hu', ''];
        yield 'impossible month with day' => ['1975-13-01', 'hu', ''];
        yield 'year out of range' => ['0975-01-01', 'hu', ''];
        yield 'text' => ['yesterday', 'hu', ''];
    }

    #[DataProvider('dates')]
    public function testDateParser(string $raw, string $locale, string $expected): void
    {
        $date = (new DateParser(PackLoader::load([$locale])))->parse($raw);

        self::assertSame($expected, $date === null ? '' : sprintf('%d-%s-%s', $date->year, $date->month ?? '?', $date->day ?? '?'));
    }

    public function testDateParserOrderHintAndDateTime(): void
    {
        $us = PackLoader::load(['en_US'], [__DIR__ . '/fixtures/us']);
        $date = (new DateParser($us))->parse('03/12/1975');
        self::assertNotNull($date);
        self::assertSame([3, 12], [$date->month, $date->day]);
        $gb = (new DateParser(PackLoader::load(['en'])))->parse('03/12/1975');
        self::assertSame([12, 3], [$gb?->month, $gb?->day]);

        $fromObject = (new DateParser(PackLoader::load(['hu'])))->parse(new \DateTimeImmutable('1975-03-12'));
        self::assertTrue($fromObject?->isFull());
        self::assertSame(12, $fromObject->day);
    }

    /** @return iterable<string, array{string|\DateTimeInterface|null, string|\DateTimeInterface|null, string, ?string}> */
    public static function dateComparisons(): iterable
    {
        yield 'exact' => ['1975-03-12', '1975-03-12', 'exact', null];
        yield 'exact other format' => ['1975.03.12.', '1975-03-12', 'exact', null];
        yield 'exact datetime object' => [new \DateTimeImmutable('1975-03-12'), '1975-03-12', 'exact', null];
        yield 'exact partial' => ['1975', '1975', 'exact', null];
        yield 'day month swapped' => ['1975-03-12', '1975-12-03', 'swapped', 'swapped_day_month'];
        yield 'equal day and month are not a swap' => ['1975-03-03', '1975-03-03', 'exact', null];
        yield 'year off by one' => ['1975-03-12', '1976-03-12', 'one_off', 'one_component_off'];
        yield 'year one digit' => ['1975-03-12', '1985-03-12', 'one_off', 'one_component_off'];
        yield 'day off by one' => ['1975-03-12', '1975-03-13', 'one_off', 'one_component_off'];
        yield 'day one digit' => ['1975-03-12', '1975-03-22', 'one_off', 'one_component_off'];
        yield 'month one digit' => ['1975-03-12', '1975-02-12', 'one_off', 'one_component_off'];
        yield 'month 12 vs 02 one digit' => ['1975-12-12', '1975-02-12', 'one_off', 'one_component_off'];
        yield 'two components off, same year month' => ['1975-03-12', '1975-03-27', 'same_year_month', null];
        yield 'same year, month and day differ' => ['1975-03-12', '1975-07-28', 'same_year', null];
        yield 'partial year vs full' => ['1975', '1975-03-12', 'same_year', null];
        yield 'partial year-month vs full, same month' => ['1975-03', '1975-03-12', 'same_year_month', null];
        yield 'partial year-month vs full, other month' => ['1975-04', '1975-03-12', 'same_year', null];
        yield 'partial year differs' => ['1976', '1975-03-12', 'disagree', null];
        yield 'disagree' => ['1975-03-12', '1980-07-28', 'disagree', null];
        yield 'unparsable probe' => ['soon', '1975-03-12', 'missing', 'unparsable'];
        yield 'unparsable candidate' => ['1975-03-12', '1975-02-30', 'missing', 'unparsable'];
        yield 'empty' => ['', '1975-03-12', 'missing', null];
        yield 'null probe' => [null, '1975-03-12', 'missing', null];
        yield 'null candidate' => ['1975-03-12', null, 'missing', null];
        yield 'empty candidate' => ['1975-03-12', '', 'missing', null];
    }

    #[DataProvider('dateComparisons')]
    public function testDate(string|\DateTimeInterface|null $probe, string|\DateTimeInterface|null $candidate, string $level, ?string $note): void
    {
        $result = (new DateComparator(PackLoader::load(['hu'])))->compare($probe, $candidate);

        self::assertSame($level, $result->level);
        self::assertSame($note, $result->note);
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function strings(): iterable
    {
        yield 'exact' => ['Árvíztűrő', 'arvizturo', 'exact'];
        yield 'close' => ['Kossuth Lajos utca', 'Kosuth Lajos utca', 'close'];
        yield 'similar' => ['Petofi Sandor', 'Petofi Sanyi utca', 'similar'];
        yield 'disagree' => ['alpha', 'omega', 'disagree'];
        yield 'blank' => ['..', 'omega', 'missing'];
        yield 'blank candidate' => ['alpha', '', 'missing'];
        yield 'null' => ['alpha', null, 'missing'];
    }

    #[DataProvider('strings')]
    public function testStringAndExact(string $probe, ?string $candidate, string $level): void
    {
        self::assertSame($level, (new StringComparator())->compare($probe, $candidate)->level);
        $exact = (new ExactComparator())->compare($probe, $candidate)->level;
        self::assertSame(match ($level) {
            'exact' => 'exact',
            'missing' => 'missing',
            default => 'disagree',
        }, $exact);
    }

    public function testExactComparatorNullAndObjects(): void
    {
        $exact = new ExactComparator();

        self::assertTrue($exact->compare(null, 'a')->isMissing());
        self::assertTrue($exact->compare('a', new \DateTimeImmutable())->isMissing());
        self::assertTrue((new StringComparator())->compare(new \DateTimeImmutable(), 'a')->isMissing());
        self::assertTrue((new DateComparator(PackLoader::load(['hu'])))->compare(new \DateTimeImmutable('2000-01-01'), new \DateTimeImmutable('2000-01-01'))->level === 'exact');
    }

    /** @return iterable<string, array{string, ?string, ?string, string, ?string}> scheme, probe, candidate, level, note */
    public static function identifiers(): iterable
    {
        yield 'valid tax id' => ['hu.tax_id', '8123456786', '812-345-6786', 'exact_valid', null];
        yield 'equal but invalid' => ['hu.tax_id', '8123456787', '8123456787', 'exact_invalid', 'checksum_invalid'];
        yield 'typo explained by the checksum' => ['hu.tax_id', '8123456787', '8123456786', 'one_edit', 'typo'];
        yield 'transposition' => ['hu.tax_id', '8123456768', '8123456786', 'one_edit', 'typo'];
        yield 'two digits off' => ['hu.tax_id', '8123456711', '8123456786', 'disagree', null];
        yield 'tax number same core' => ['hu.tax_number', '12345676-2-42', '12345676-1-13', 'same_core', 'same_core'];
        yield 'tax number core vs full' => ['hu.tax_number', '12345676', '12345676-2-42', 'same_core', 'same_core'];
        yield 'tax number different core' => ['hu.tax_number', '10773381-2-41', '12345676-2-42', 'disagree', 'both_valid'];
        yield 'both valid one edit apart is not a typo' => ['generic', 'ABC12', 'ABC13', 'disagree', 'both_valid'];
        yield 'generic exact' => ['generic', 'ab-123', 'AB 123', 'exact_valid', null];
        yield 'missing' => ['hu.tax_id', '', '8123456786', 'missing', null];
        yield 'missing candidate' => ['hu.tax_id', '8123456786', ' - ', 'missing', null];
        yield 'null probe' => ['hu.tax_id', null, '8123456786', 'missing', null];
        yield 'null candidate' => ['hu.tax_id', '8123456786', null, 'missing', null];
    }

    #[DataProvider('identifiers')]
    public function testIdentifier(string $scheme, ?string $probe, ?string $candidate, string $level, ?string $note): void
    {
        $comparator = new IdentifierComparator((new IdSchemes(PackLoader::load(['hu', 'en'])))->get($scheme));
        $result = $comparator->compare($probe, $candidate);

        self::assertSame($level, $result->level);
        self::assertSame($note, $result->note);
    }

    /** @return iterable<string, array{Comparator}> */
    public static function allComparators(): iterable
    {
        $pack = PackLoader::load(['hu', 'en']);
        yield 'person' => [new PersonNameComparator($pack)];
        yield 'company' => [new CompanyNameComparator($pack)];
        yield 'date' => [new DateComparator($pack)];
        yield 'place' => [new PlaceComparator($pack)];
        yield 'identifier' => [new IdentifierComparator((new IdSchemes($pack))->get('hu.tax_id'))];
        yield 'string' => [new StringComparator()];
        yield 'exact' => [new ExactComparator()];
    }

    #[DataProvider('allComparators')]
    public function testPriorsAreADistributionWithDecreasingBayesFactors(Comparator $comparator): void
    {
        $levels = $comparator->levels();
        self::assertSame('missing', end($levels));
        $priors = $comparator->priors();
        self::assertSame(array_slice($levels, 0, -1), array_keys($priors), 'priors cover the levels, best first, without missing');
        $m = $u = 0.0;
        $previous = INF;
        foreach ($priors as $level => [$pm, $pu]) {
            $m += $pm;
            $u += $pu;
            $factor = $pm / $pu;
            self::assertLessThan($previous, $factor, sprintf('the Bayes factor of "%s" decreases', $level));
            $previous = $factor;
        }
        self::assertEqualsWithDelta(1.0, $m, 1e-9, 'm sums to 1');
        self::assertEqualsWithDelta(1.0, $u, 1e-9, 'u sums to 1');
        $ordered = array_values($priors);
        $first = $ordered[0];
        $last = $ordered[count($ordered) - 1];
        self::assertGreaterThan(1.0, $first[0] / $first[1], 'the best level is evidence for a match');
        self::assertLessThan(1.0, $last[0] / $last[1], 'disagreement is evidence against');
    }
}
