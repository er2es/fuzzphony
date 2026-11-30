<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Text\Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalePackTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function shipped(): iterable
    {
        yield 'hu' => ['hu'];
        yield 'en' => ['en'];
    }

    #[DataProvider('shipped')]
    public function testShippedPacksAreValidAndEveryEntryIsNormalised(string $locale): void
    {
        $pack = PackLoader::load([$locale]);

        self::assertNotSame([], $pack->nicknames);
        self::assertNotSame([], $pack->titles);
        self::assertNotSame([], $pack->legalForms);
        foreach ([...array_keys($pack->nicknames), ...$pack->nicknames, ...array_keys($pack->legalForms), ...array_keys($pack->places), ...$pack->places, ...$pack->regions, ...$pack->companyStop] as $entry) {
            self::assertSame(Normalizer::normalize($entry), $entry);
        }
    }

    public function testScalarSettingsOfTheShippedPacks(): void
    {
        $hu = PackLoader::load(['hu']);
        $en = PackLoader::load(['en']);

        self::assertSame(['family_given', 'ne', 'ymd'], [$hu->nameOrder, $hu->marriedSuffix, $hu->dateOrder]);
        self::assertSame(['given_family', null, 'dmy'], [$en->nameOrder, $en->marriedSuffix, $en->dateOrder]);
        self::assertSame('istvan', $hu->nicknames['pista']);
        self::assertSame('robert', $en->nicknames['bob']);
    }

    public function testSeveralLocalesMergeInOrderFirstWins(): void
    {
        $merged = PackLoader::load(['hu', 'en']);

        self::assertSame('family_given', $merged->nameOrder);
        self::assertSame('ne', $merged->marriedSuffix);
        self::assertContains('jr', $merged->suffixes);
        self::assertContains('ifj', $merged->titles);
        self::assertSame('istvan', $merged->nicknames['pista']);
        self::assertSame('robert', $merged->nicknames['bob']);
        self::assertContains('en.us_ein', $merged->idSchemes);
        self::assertContains('hu.tax_id', $merged->idSchemes);
        // en first: its order and date order win, the hu married rule is still available
        $reversed = PackLoader::load(['en', 'hu']);
        self::assertSame(['given_family', 'dmy', 'ne'], [$reversed->nameOrder, $reversed->dateOrder, $reversed->marriedSuffix]);

        $a = new LocalePack(nicknames: ['x' => 'one'], places: ['p' => 'a'], marriedSuffix: null);
        $b = new LocalePack(nicknames: ['x' => 'two', 'y' => 'three'], places: ['p' => 'b'], marriedSuffix: 'ne');
        $union = LocalePack::merge($a, $b);
        self::assertSame(['x' => 'one', 'y' => 'three'], $union->nicknames);
        self::assertSame('ne', $union->marriedSuffix);
    }

    public function testAnExtraPathExtendsAndOverridesAShippedPack(): void
    {
        $dir = sys_get_temp_dir() . '/fz-pack-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/hu.php', "<?php return ['nicknames' => ['pista' => 'pistike', 'zozo' => 'zoltan']];");
        try {
            $pack = PackLoader::load(['hu'], [$dir . '/']);
            self::assertSame('pistike', $pack->nicknames['pista'], 'the extra file wins on a conflict');
            self::assertSame('zoltan', $pack->nicknames['zozo']);
            self::assertSame('katalin', $pack->nicknames['kati'], 'the rest of the shipped pack stays');
            self::assertSame('ne', $pack->marriedSuffix);
        } finally {
            unlink($dir . '/hu.php');
            rmdir($dir);
        }
    }

    public function testAnExtraPathMayAddALocaleThatIsNotShipped(): void
    {
        $dir = sys_get_temp_dir() . '/fz-pack-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/de.php', "<?php return ['name_order' => 'given_family', 'titles' => ['herr']];");
        try {
            self::assertSame(['herr'], PackLoader::load(['de'], [$dir])->titles);
        } finally {
            unlink($dir . '/de.php');
            rmdir($dir);
        }
    }

    /** @return iterable<string, array{array<array-key, mixed>, string}> */
    public static function invalid(): iterable
    {
        yield 'unknown key with hint' => [['titels' => []], 'unknown key "titels" (did you mean "titles"?)'];
        yield 'unknown key without hint' => [['zzzzzzzzzzzzzzzz' => 1], 'unknown key "zzzzzzzzzzzzzzzz"'];
        yield 'not normalised entry' => [['titles' => ['Dr']], 'titles[0]: "Dr" is not in the normalised form ("dr")'];
        yield 'not normalised map key' => [['nicknames' => ['Pista' => 'istvan']], 'nicknames key: "Pista" is not in the normalised form'];
        yield 'not normalised map value' => [['nicknames' => ['pista' => 'István']], 'nicknames[pista]: "István" is not in the normalised form ("istvan")'];
        yield 'list expected' => [['titles' => 'dr'], 'titles must be a list of strings'];
        yield 'associative list' => [['titles' => ['a' => 'dr']], 'titles must be a list of strings'];
        yield 'empty entry' => [['titles' => ['']], 'titles[0]: expected a non-empty string'];
        yield 'non string entry' => [['suffixes' => [3]], 'suffixes[0]: expected a non-empty string'];
        yield 'map expected' => [['places' => 'x'], 'places must be a map of strings'];
        yield 'map value not a string' => [['places' => ['x' => 3]], 'places[x]: expected a non-empty string'];
        yield 'bad name order' => [['name_order' => 'sideways'], 'name_order must be one of family_given, given_family'];
        yield 'bad date order' => [['date_order' => 5], 'date_order must be one of ymd, dmy, mdy'];
        yield 'married shape' => [['married' => ['prefix' => 'x']], 'married must be an array with the key "suffix" only'];
        yield 'married not an array' => [['married' => 'ne'], 'married must be an array with the key "suffix" only'];
        yield 'married suffix not normalised' => [['married' => ['suffix' => 'né']], 'married.suffix: "né" is not in the normalised form ("ne")'];
        yield 'id schemes shape' => [['id_schemes' => 'hu.tax_id'], 'id_schemes must be a list of non-empty strings'];
        yield 'id schemes entry' => [['id_schemes' => ['']], 'id_schemes must be a list of non-empty strings'];
    }

    /** @param array<array-key, mixed> $data */
    #[DataProvider('invalid')]
    public function testValidationReportsTheProblem(array $data, string $message): void
    {
        try {
            LocalePack::fromArray('xx', $data);
            self::fail('expected InvalidDefinition');
        } catch (InvalidDefinition $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertStringContainsString('locale pack xx', $e->getMessage());
        }
    }

    public function testAllProblemsAreListedTogether(): void
    {
        try {
            LocalePack::fromArray('xx', ['titels' => [], 'titles' => ['Dr'], 'name_order' => 'x']);
            self::fail('expected InvalidDefinition');
        } catch (InvalidDefinition $e) {
            self::assertCount(3, $e->violations);
        }
    }

    public function testLoaderErrors(): void
    {
        foreach ([[[], 'at least one locale'], [['hu_HU_X'], 'a locale is a code'], [['zz'], 'no pack file found']] as [$locales, $message]) {
            try {
                PackLoader::load($locales);
                self::fail('expected InvalidDefinition for ' . $message);
            } catch (InvalidDefinition $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        $dir = sys_get_temp_dir() . '/fz-pack-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/zz.php', '<?php return 5;');
        try {
            $this->expectException(InvalidDefinition::class);
            $this->expectExceptionMessageMatches('/the file must return an array/');
            PackLoader::load(['zz'], [$dir]);
        } finally {
            unlink($dir . '/zz.php');
            rmdir($dir);
        }
    }
}
