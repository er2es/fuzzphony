<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Bundle;

use Fuzzphony\Bundle\Command\LinkagePlacesCheckCommand;
use Fuzzphony\Bundle\Command\LinkagePlacesCompareCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class LinkagePlacesCommandsTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-pcmd-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/en.sample.csv', $this->dir . '/en.places.csv');
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*') as $f) {
            unlink((string) $f);
        }
        rmdir($this->dir);
    }

    /**
     * @return array{rows: int, names: int, fingerprint: string, warnings: list<string>, violations: list<string>, gazetteer: bool, pairs: list<array{without: array{level: string}, with: array{level: string}, a_id: ?string}>}
     */
    private function decode(CommandTester $tester): array
    {
        $out = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($out);
        /** @var array{rows: int, names: int, fingerprint: string, warnings: list<string>, violations: list<string>, gazetteer: bool, pairs: list<array{without: array{level: string}, with: array{level: string}, a_id: ?string}>} $out */

        return $out;
    }

    public function testCheckJsonReportsRowsNamesFingerprintAndWarnings(): void
    {
        $tester = new CommandTester(new LinkagePlacesCheckCommand());

        self::assertSame(0, $tester->execute(['file' => $this->dir . '/en.places.csv', '--format' => 'json']));
        $out = $this->decode($tester);
        self::assertSame(147, $out['rows']);
        self::assertSame([], $out['warnings']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $out['fingerprint']);
    }

    public function testCheckJsonReportsAMalformedFileAndAMissingOne(): void
    {
        file_put_contents($this->dir . '/bad.places.csv', "id,name,kind\na,A,bogus\n");
        $tester = new CommandTester(new LinkagePlacesCheckCommand());

        self::assertSame(1, $tester->execute(['file' => $this->dir . '/bad.places.csv', '--format' => 'json']));
        $out = $this->decode($tester);
        self::assertNotSame([], $out['violations']);
        self::assertSame(1, $tester->execute(['file' => $this->dir . '/missing.csv', '--format' => 'json']));
        self::assertSame(1, $tester->execute(['file' => $this->dir . '/missing.csv']));
        self::assertSame(0, $tester->execute(['file' => $this->dir . '/en.places.csv']));
        self::assertStringContainsString('The gazetteer is sound', $tester->getDisplay());
    }

    public function testCheckPrintsTheWarningsOfAGazetteerThatLoads(): void
    {
        file_put_contents($this->dir . '/warn.places.csv', "id,name,kind,parent\nx:a,Xx,canonical,zz\n");
        $tester = new CommandTester(new LinkagePlacesCheckCommand());

        self::assertSame(0, $tester->execute(['file' => $this->dir . '/warn.places.csv']));
        self::assertStringContainsString('orphan parent "zz" of "x:a"', $tester->getDisplay());
        self::assertStringContainsString('The gazetteer loads, with 1 warning(s).', $tester->getDisplay());
    }

    public function testCompareTakesTheLocalesOfTheProfilesAndReportsAnUnknownLocale(): void
    {
        $index = \Fuzzphony\Core\Definition\IndexDefinition::builder('people')->fromTable('p')->field('name', 'A', fuzzy: true)->build();
        $profiles = new \Fuzzphony\RecordLinkage\Definition\ProfileRegistry(new \Fuzzphony\Core\Registry\IndexRegistry([$index]));
        $profiles->register(\Fuzzphony\RecordLinkage\Definition\ProfileLoader::fromArray('p', ['index' => 'people', 'locales' => ['en'], 'compare' => ['name' => 'person_name'], 'block' => ['name']]), 'test');

        $tester = new CommandTester(new LinkagePlacesCompareCommand($profiles));
        self::assertSame(0, $tester->execute(['a' => 'Leeds', 'b' => 'Leeds', '--format' => 'json']));
        self::assertSame('exact', $this->decode($tester)['pairs'][0]['with']['level']);

        $plain = new CommandTester(new LinkagePlacesCompareCommand());
        self::assertSame(0, $plain->execute(['a' => 'Leeds', 'b' => 'Leeds', '--format' => 'json']), 'without profiles: hu and en');
        self::assertSame(1, $plain->execute(['a' => 'Leeds', 'b' => 'Leeds', '--locale' => ['zz']]));
        self::assertStringContainsString('zz', $plain->getDisplay());
    }

    public function testCompareWithAndWithoutTheGazetteer(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--locale' => ['en'], '--path' => [$this->dir], '--format' => 'json', '--pair' => ['Leeds|Bradford', 'Leeds|Houston']]));
        $out = $this->decode($tester);
        self::assertTrue($out['gazetteer']);
        self::assertSame('disagree', $out['pairs'][0]['without']['level']);
        self::assertSame('exact', $out['pairs'][0]['with']['level']);
        self::assertSame('at:vienna', $out['pairs'][0]['a_id']);
        self::assertSame('same_region', $out['pairs'][1]['with']['level']);
        self::assertSame('disagree', $out['pairs'][2]['with']['level']);
    }

    public function testCompareTableAndNoGazetteerAndBadInput(): void
    {
        $tester = new CommandTester(new LinkagePlacesCompareCommand());

        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--locale' => ['en']]));
        self::assertStringContainsString('No gazetteer found', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['a' => 'Vienna', 'b' => 'Wien', '--locale' => ['en'], '--path' => [$this->dir]]));
        self::assertStringContainsString('at:vienna / at:vienna', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['a' => 'Vienna']));
        self::assertSame(1, $tester->execute([]));
        self::assertSame(1, $tester->execute(['--pair' => ['no-bar']]));
    }
}
