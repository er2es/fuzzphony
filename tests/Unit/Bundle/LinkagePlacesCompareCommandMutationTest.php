<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use Fuzzphony\Bundle\Command\LinkagePlacesCompareCommand;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Registry\IndexRegistry;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Pins the exact output and the defaults of the places:compare command (mutation round 1.2.4). */
final class LinkagePlacesCompareCommandMutationTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-pcm-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        mkdir($this->dir . '/en');
        mkdir($this->dir . '/hu');
        mkdir($this->dir . '/packs');
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/en.sample.csv', $this->dir . '/en/en.places.csv');
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/en.sample.csv', $this->dir . '/hu/hu.places.csv');
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/locale/en.php', $this->dir . '/packs/zz.php');
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*/*') as $f) {
            unlink((string) $f);
        }
        foreach ((array) glob($this->dir . '/*') as $f) {
            rmdir((string) $f);
        }
        rmdir($this->dir);
    }

    /** @return array<string, mixed> */
    private function json(CommandTester $tester): array
    {
        $out = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($out);

        /** @var array<string, mixed> $out */
        return $out;
    }

    /**
     * @param list<string> $locales
     * @param list<string> $localePaths
     * @param list<string> $gazetteerPaths
     */
    private function registry(array $locales, array $localePaths = [], array $gazetteerPaths = []): ProfileRegistry
    {
        $index = IndexDefinition::builder('people')->fromTable('p')->field('name', 'A', fuzzy: true)->build();
        $profiles = new ProfileRegistry(new IndexRegistry([$index]), $localePaths, $gazetteerPaths);
        $profiles->register(ProfileLoader::fromArray('p', ['index' => 'people', 'locales' => $locales, 'compare' => ['name' => 'person_name'], 'block' => ['name']]), 'test');

        return $profiles;
    }

    public function testASingleArgumentIsRefusedWithTheDedicatedMessage(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(1, $tester->execute(['a' => 'Vienna']));
        self::assertStringContainsString('Give both places, or use --pair="A|B".', $tester->getDisplay());
        self::assertStringNotContainsString('Give two places', $tester->getDisplay());
    }

    public function testNoPlacesAndABadPairHaveTheirOwnMessages(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Give two places, or --pair="A|B".', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['--pair' => ['no-bar']]));
        self::assertStringContainsString('"no-bar" is not "A|B".', $tester->getDisplay());
    }

    public function testThePairIsSplitOnTheFirstBarOnly(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['--pair' => ['Leeds|Bradford|x'], '--locale' => ['en'], '--format' => 'json']));
        /** @var array<int, array{b: string}> $pair */
        $pair = $this->json($tester)['pairs'];
        self::assertIsArray($pair);
        self::assertSame('Bradford|x', $pair[0]['b']);
    }

    public function testTheSimilarityIsRoundedToThreeDecimalsAndAMissingOneIsZero(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--locale' => ['en'], '--path' => [$this->dir . '/en'], '--format' => 'json', '--pair' => ['Leeds|Bradford', 'Leeds|Lieds', 'Leeds|']]));
        /** @var array<int, array{with: array{similarity: float}, without: array{similarity: float}}> $pairs */
        $pairs = $this->json($tester)['pairs'];
        self::assertIsArray($pairs);
        self::assertEqualsWithDelta(0.75, $pairs[0]['without']['similarity'], 1e-12);
        self::assertEqualsWithDelta(1.0, $pairs[0]['with']['similarity'], 1e-12);
        self::assertEqualsWithDelta(0.442, $pairs[1]['without']['similarity'], 1e-12);
        self::assertEqualsWithDelta(0.442, $pairs[1]['with']['similarity'], 1e-12);
        self::assertEqualsWithDelta(0.88, $pairs[2]['without']['similarity'], 1e-12);
        self::assertEqualsWithDelta(0.0, $pairs[3]['without']['similarity'], 1e-12);
        self::assertEqualsWithDelta(0.0, $pairs[3]['with']['similarity'], 1e-12);
    }

    public function testTheLabelsOfBothSidesAreOnlySetForKnownPlaces(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['a' => 'Leeds', 'b' => 'Lieds', '--locale' => ['en'], '--path' => [$this->dir . '/en'], '--format' => 'json', '--pair' => ['Lieds|Leeds']]));
        /** @var array<int, array{a_label: ?string, b_label: ?string}> $pairs */
        $pairs = $this->json($tester)['pairs'];
        self::assertIsArray($pairs);
        self::assertSame('leeds', $pairs[0]['a_label']);
        self::assertNull($pairs[0]['b_label']);
        self::assertNull($pairs[1]['a_label']);
        self::assertSame('leeds', $pairs[1]['b_label']);
    }

    public function testTheJsonKeepsUnicodeUnescaped(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['a' => 'Győr', 'b' => 'Győr', '--locale' => ['en'], '--format' => 'json']));
        self::assertStringContainsString('Győr', $tester->getDisplay());
    }

    public function testTheTableShowsEveryColumnWithTheExactCells(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--locale' => ['en'], '--path' => [$this->dir . '/en'], '--pair' => ['Leeds|Bradford']]));
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/\bA\s+B\s+without\s+with\s+ids\b/', $display);
        self::assertMatchesRegularExpression('/Vienna\s+Wien\s+disagree \(0\.75\)\s+exact \(1\)\s+at:vienna \/ at:vienna\s/', $display);
        self::assertMatchesRegularExpression('/Leeds\s+Bradford\s+disagree \(0\.442\)\s+same_region \(0\.442\)\s+uk:leeds \/ uk:bradford\s/', $display);
    }

    public function testTheTableShowsADashForAPlaceWithoutAnId(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['a' => 'x', 'b' => 'y', '--locale' => ['en']]));
        self::assertMatchesRegularExpression('/x\s+y\s+disagree \(0\)\s+disagree \(0\)\s+- \/ -\s/', $tester->getDisplay());
    }

    public function testTheConfiguredGazetteerPathsAndLocalePathsAreUsedByDefault(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand($this->registry(['en'], [$this->dir . '/packs'], [$this->dir . '/en'])));

        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--format' => 'json']));
        self::assertTrue($this->json($tester)['gazetteer']);

        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--locale' => ['zz'], '--format' => 'json']), 'zz exists only as an extra locale pack path');
        self::assertFalse($this->json($tester)['gazetteer'], 'no zz.places.csv');
        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--locale' => ['en'], '--path' => [$this->dir . '/hu'], '--format' => 'json']));
        self::assertFalse($this->json($tester)['gazetteer'], 'an explicit --path replaces the configured one');
    }

    public function testTheLocalesOfTheProfilesDecideWhichGazetteerLoads(): void
    {
        $hu = new CommandTester(new LinkagePlacesCompareCommand($this->registry(['hu'])));
        self::assertSame(0, $hu->execute(['a' => 'Vienna', 'b' => 'Wien', '--path' => [$this->dir . '/en'], '--format' => 'json']));
        self::assertFalse($this->json($hu)['gazetteer'], 'the profile is hu only, the directory has en');

        $en = new CommandTester(new LinkagePlacesCompareCommand($this->registry(['en'])));
        self::assertSame(0, $en->execute(['a' => 'Vienna', 'b' => 'Wien', '--path' => [$this->dir . '/en'], '--format' => 'json']));
        self::assertTrue($this->json($en)['gazetteer']);
    }

    public function testWithoutProfilesTheDefaultLocalesAreHuAndEn(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--path' => [$this->dir . '/hu'], '--format' => 'json']));
        self::assertTrue($this->json($tester)['gazetteer'], 'hu is one of the defaults');
        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--path' => [$this->dir . '/en'], '--format' => 'json']));
        self::assertTrue($this->json($tester)['gazetteer'], 'en is the other');
    }
}
