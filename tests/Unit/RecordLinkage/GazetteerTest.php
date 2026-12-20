<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Locale\Gazetteer;
use Fuzzphony\RecordLinkage\Locale\GazetteerLoader;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Parse\PlaceParser;
use Fuzzphony\RecordLinkage\Text\Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GazetteerTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-gaz-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/hu.sample.csv', $this->dir . '/hu.places.csv');
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*') as $f) {
            unlink((string) $f);
        }
        rmdir($this->dir);
    }

    private function comparator(bool $gazetteer = true): PlaceComparator
    {
        return new PlaceComparator(PackLoader::load(['hu'], [], $gazetteer ? [$this->dir] : []));
    }

    private function write(string $content): string
    {
        file_put_contents($this->dir . '/hu.places.csv', $content);

        return $this->dir . '/hu.places.csv';
    }

    public function testNoPathMeansNoGazetteerAndIdenticalPack(): void
    {
        self::assertNull(PackLoader::load(['hu'])->gazetteer);
        self::assertEquals(PackLoader::load(['hu', 'en']), PackLoader::load(['hu', 'en'], [], []));
        self::assertNull(PackLoader::load(['hu'], [], [$this->dir . '/nowhere'])->gazetteer);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unchanged(): iterable
    {
        foreach ([['Budapest', 'Bp.'], ['Szeged II. kerület', 'Szeged'], ['Debrecen', 'Debrecne'], ['Szeged', 'Hódmezővásárhely'], ['Szeged', 'Pécs'], ['Alsóbelsőfalva', 'Pécs'], ['', 'Szeged']] as [$a, $b]) {
            yield $a . '|' . $b => [$a, $b];
        }
    }

    #[DataProvider('unchanged')]
    public function testDefaultConfigBehavesAsBefore(string $a, string $b): void
    {
        $off = $this->comparator(false)->compare($a, $b);
        $plain = new PlaceComparator(PackLoader::load(['hu']))->compare($a, $b);

        self::assertSame($plain->level, $off->level);
        self::assertSame($plain->similarity, $off->similarity);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function levels(): iterable
    {
        yield 'historical = current' => ['Pozsony', 'Bratislava', 'exact'];
        yield 'accents and case' => ['KOLOZSVÁR', 'cluj-napoca', 'exact'];
        yield 'alias' => ['Bp.', 'Budapest', 'exact'];
        yield 'same district, two spellings' => ['Budapest XI. ker.', 'Budapest XI. kerület', 'exact'];
        yield 'ancestor vs descendant' => ['Budapest', 'Budapest XI. kerület', 'close'];
        yield 'descendant vs ancestor' => ['Budapest XI. ker.', 'Bp', 'close'];
        yield 'siblings share a city' => ['Budapest XI. ker.', 'Budapest XII. ker.', 'same_region'];
        yield 'city and its region' => ['Budapest', 'Közép-Magyarország', 'close'];
        yield 'two cities of one region' => ['Budapest', 'Szentendre', 'same_region'];
        yield 'two counties seats' => ['Debrecen', 'Pécs', 'disagree'];
        yield 'unknown vs known' => ['Alsóbelsőfalva', 'Pécs', 'disagree'];
        yield 'close spelling still' => ['Debrecen', 'Debrecne', 'close'];
        yield 'missing' => ['', 'Pécs', 'missing'];
    }

    #[DataProvider('levels')]
    public function testLevels(string $a, string $b, string $level): void
    {
        $result = $this->comparator()->compare($a, $b);

        self::assertSame($level, $result->level);
        if ($level === 'close' && Normalizer::normalize($a) !== Normalizer::normalize($b)) {
            self::assertGreaterThanOrEqual(0.90, $result->similarity);
        }
    }

    public function testParserIdsAndAncestors(): void
    {
        $parser = new PlaceParser(PackLoader::load(['hu'], [], [$this->dir]));

        self::assertSame('hu:budapest-xi', $parser->id('Budapest XI. kerület'));
        self::assertSame(['hu:budapest', 'hu:central'], $parser->ancestors('hu:budapest-xi'));
        self::assertSame('sk:bratislava', $parser->id('pozsony'));
        self::assertSame('bratislava', $parser->parse('Pozsony'));
        self::assertNull($parser->id('Nowhere'));
        self::assertSame('szeged', $parser->parse('Szeged II. ker.'));
        self::assertNull(new PlaceParser(PackLoader::load(['hu']))->id('Budapest'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function englishLevels(): iterable
    {
        yield 'exonym = endonym' => ['Vienna', 'Wien', 'exact'];
        yield 'Cologne / Koeln' => ['Cologne', 'Koeln', 'exact'];
        yield 'Florence / Firenze' => ['florence', 'FIRENZE', 'exact'];
        yield 'a historical name' => ['Danzig', 'Gdansk', 'exact'];
        yield 'two cities of one county' => ['Leeds', 'Bradford', 'same_region'];
        yield 'a borough and its city' => ['Brooklyn', 'New York City', 'close'];
        yield 'two cities of one state' => ['Houston', 'Austin', 'same_region'];
        yield 'two far cities' => ['Leeds', 'Houston', 'disagree'];
    }

    #[DataProvider('englishLevels')]
    public function testEnglishSampleLevels(string $a, string $b, string $level): void
    {
        $dir = $this->dir . '/en';
        mkdir($dir);
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/en.sample.csv', $dir . '/en.places.csv');
        try {
            self::assertSame([], GazetteerLoader::read($dir . '/en.places.csv')->warnings);
            self::assertSame($level, new PlaceComparator(PackLoader::load(['en'], [], [$dir]))->compare($a, $b)->level);
        } finally {
            unlink($dir . '/en.places.csv');
            rmdir($dir);
        }
    }

    public function testSampleLoadsCleanAndCanonicalIsIdempotent(): void
    {
        $gazetteer = GazetteerLoader::read($this->dir . '/hu.places.csv');

        self::assertSame([], $gazetteer->warnings);
        self::assertGreaterThan(80, $gazetteer->names());
        foreach (['bp', 'pozsony', 'budapest xi ker', 'szeged'] as $name) {
            $id = $gazetteer->canonical($name);
            self::assertNotNull($id);
            self::assertSame($id, $gazetteer->canonical($gazetteer->label($id)));
            self::assertNotContains($id, $gazetteer->ancestors($id));
        }
    }

    public function testAmbiguousNameIsDroppedAndReported(): void
    {
        $g = Gazetteer::fromRows([
            ['id' => 'a', 'name' => 'Newtown', 'kind' => 'canonical'],
            ['id' => 'b', 'name' => 'newtown', 'kind' => 'alias'],
            ['id' => 'b', 'name' => 'Oldtown', 'kind' => 'canonical'],
        ], 'x');

        self::assertNull($g->canonical('newtown'));
        self::assertSame('b', $g->canonical('oldtown'));
        self::assertStringContainsString('ambiguous', $g->warnings[0]);
    }

    public function testOrphanParentWarnsAndCycleThrows(): void
    {
        $g = Gazetteer::fromRows([['id' => 'a', 'name' => 'A', 'kind' => 'canonical', 'parent' => 'zz']], 'x');
        self::assertSame([], $g->ancestors('a'));
        self::assertStringContainsString('orphan', $g->warnings[0]);

        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessageMatches('/cycle/');
        Gazetteer::fromRows([['id' => 'a', 'name' => 'A', 'kind' => 'canonical', 'parent' => 'b'], ['id' => 'b', 'name' => 'B', 'kind' => 'canonical', 'parent' => 'a']], 'x');
    }

    /** @return iterable<string, array{list<array<string, string>>}> */
    public static function badRows(): iterable
    {
        yield 'no name' => [[['id' => 'a', 'name' => '', 'kind' => 'canonical']]];
        yield 'bad kind' => [[['id' => 'a', 'name' => 'A', 'kind' => 'town']]];
        yield 'bad year' => [[['id' => 'a', 'name' => 'A', 'kind' => 'alias', 'valid_to' => '19xx']]];
        yield 'two parents' => [[['id' => 'a', 'name' => 'A', 'kind' => 'canonical', 'parent' => 'b'], ['id' => 'a', 'name' => 'A2', 'kind' => 'alias', 'parent' => 'c']]];
    }

    /** @param list<array<string, string>> $rows */
    #[DataProvider('badRows')]
    public function testMalformedRowsAreRejected(array $rows): void
    {
        $this->expectException(InvalidDefinition::class);
        Gazetteer::fromRows($rows, 'x');
    }

    public function testCsvBomCrlfAccentsAndBlankLines(): void
    {
        $file = $this->write("\xEF\xBB\xBFid,name,kind,parent,valid_to\r\nhu:p,Pécs,canonical,,\r\n\r\nhu:p,Fünfkirchen,historical,,1920\r\n");
        $g = GazetteerLoader::read($file);

        self::assertSame('hu:p', $g->canonical('funfkirchen'));
        self::assertSame(2, $g->rows);
    }

    public function testFileLimitsHeaderAndNoPhpFiles(): void
    {
        $rejected = 0;
        foreach (["id,name\nx,y\n", "id,name,kind,extra\nx,y,alias,z\n", "id,name,kind,name\nx,y,alias,z\n", str_repeat('x', GazetteerLoader::MAX_BYTES + 1)] as $bad) {
            try {
                GazetteerLoader::read($this->write($bad));
            } catch (InvalidDefinition) {
                ++$rejected;
            }
        }
        self::assertSame(4, $rejected, 'a duplicate header column is a header error too');
        unlink($this->dir . '/hu.places.csv');
        file_put_contents($this->dir . '/hu.places.php', "<?php throw new \\Exception('executed');");
        self::assertNull(GazetteerLoader::load([$this->dir], ['hu']), 'a .php file is never read, let alone executed');
    }

    public function testMergeReportsAmbiguousIdsAcrossFilesInsteadOfWinning(): void
    {
        $a = Gazetteer::fromRows([['id' => 'x1', 'name' => 'Xx', 'kind' => 'canonical'], ['id' => 'k', 'name' => 'Kk', 'kind' => 'canonical']], 'a');
        $b = Gazetteer::fromRows([['id' => 'x2', 'name' => 'Xx', 'kind' => 'canonical']], 'b');
        $c = Gazetteer::fromRows([['id' => 'x3', 'name' => 'Xx', 'kind' => 'canonical']], 'c');

        $merged = Gazetteer::merge($a, $b, $c);
        self::assertNull($merged->canonical('xx'), 'dropped, not revived by a third file');
        self::assertSame('k', $merged->canonical('kk'));
        self::assertStringContainsString('ambiguous name "xx"', $merged->warnings[0]);
        self::assertNotSame($a->fingerprint(), $b->fingerprint());
        self::assertSame($a->fingerprint(), Gazetteer::fromRows([['id' => 'x1', 'name' => 'XX', 'kind' => 'alias'], ['id' => 'k', 'name' => 'KK', 'kind' => 'alias']], 'a')->fingerprint());
    }

    public function testMergeReportsACycleOnlyTheCombinationMakes(): void
    {
        $a = Gazetteer::fromRows([['id' => 'a', 'name' => 'Aa', 'kind' => 'canonical', 'parent' => 'b'], ['id' => 'b', 'name' => 'Bb', 'kind' => 'canonical']], 'one');
        $b = Gazetteer::fromRows([['id' => 'b', 'name' => 'Bb', 'kind' => 'canonical', 'parent' => 'a'], ['id' => 'a', 'name' => 'Aa', 'kind' => 'canonical']], 'two');

        $merged = Gazetteer::merge($a, $b);
        self::assertSame([], $merged->ancestors('a'));
        self::assertSame([], $merged->ancestors('b'));
        self::assertStringContainsString('cycle', implode(' ', $merged->warnings));
    }

    public function testMergeReportsADifferentParentInALaterFile(): void
    {
        $a = Gazetteer::fromRows([['id' => 'a', 'name' => 'Aa', 'kind' => 'canonical', 'parent' => 'p'], ['id' => 'p', 'name' => 'Pp', 'kind' => 'canonical'], ['id' => 'q', 'name' => 'Qq', 'kind' => 'canonical']], 'one');
        $b = Gazetteer::fromRows([['id' => 'a', 'name' => 'Aa', 'kind' => 'canonical', 'parent' => 'q'], ['id' => 'q', 'name' => 'Qq', 'kind' => 'canonical']], 'two');

        $merged = Gazetteer::merge($a, $b);
        self::assertSame(['p'], $merged->ancestors('a'));
        self::assertStringContainsString('first is kept', implode(' ', $merged->warnings));
    }

    public function testTheLabelDoesNotDependOnTheRowOrder(): void
    {
        $rows = [['id' => 'a', 'name' => 'Bp', 'kind' => 'alias'], ['id' => 'a', 'name' => 'Budapest', 'kind' => 'canonical'], ['id' => 'a', 'name' => 'Pest', 'kind' => 'district'], ['id' => 'a', 'name' => 'Aa', 'kind' => 'alias']];
        $forward = Gazetteer::fromRows($rows, 'x');
        $backward = Gazetteer::fromRows(array_reverse($rows), 'x');

        self::assertSame('budapest', $forward->label('a'));
        self::assertSame('budapest', $backward->label('a'), 'canonical wins whatever the order');
        self::assertSame($forward->fingerprint(), $backward->fingerprint());
        $noCanonical = Gazetteer::fromRows([['id' => 'a', 'name' => 'Zz', 'kind' => 'alias'], ['id' => 'a', 'name' => 'Aa', 'kind' => 'alias']], 'x');
        self::assertSame('aa', $noCanonical->label('a'), 'a tie goes to the smallest name');
    }

    public function testASharedRootCountsAsSameRegionSoTheTopLevelShouldBeARegion(): void
    {
        $g = Gazetteer::fromRows([
            ['id' => 'hu', 'name' => 'Hungary', 'kind' => 'canonical'],
            ['id' => 'a', 'name' => 'Alpha', 'kind' => 'canonical', 'parent' => 'hu'],
            ['id' => 'b', 'name' => 'Beta', 'kind' => 'canonical', 'parent' => 'hu'],
        ], 'x');

        self::assertSame(['hu'], array_intersect($g->ancestors('a'), $g->ancestors('b')), 'documented: every in-country pair shares the country root, keep the top level at region size');
    }

    public function testAFileEditedTwiceInOneSecondWithTheSameSizeIsReadAgain(): void
    {
        $file = sys_get_temp_dir() . '/fz-gz-' . bin2hex(random_bytes(4)) . '/hu.places.csv';
        mkdir(dirname($file));
        file_put_contents($file, "id,name,kind,parent,valid_to\nsk:bratislava,Bratislava,canonical,,\nsk:bratislava,Pozsony,historical,,\n");
        $first = GazetteerLoader::read($file)->fingerprint();
        file_put_contents($file, "id,name,kind,parent,valid_to\nsk:bratislava,Bratislava,canonical,,\nsk:bratislava,Pozsonx,historical,,\n");
        touch($file, time()); // the same size, the same second

        self::assertNotSame($first, GazetteerLoader::read($file)->fingerprint());
        unlink($file);
        rmdir(dirname($file));
    }
    public function testAFileWithMoreRowsThanTheLimitIsRefused(): void
    {
        $rows = "id,name,kind\n" . implode("\n", array_map(static fn(int $i): string => $i . ",Place" . $i . ",city", range(1, GazetteerLoader::MAX_ROWS + 1))) . "\n";
        $file = $this->write($rows);
        try {
            GazetteerLoader::read($file);
            self::fail("too many rows");
        } catch (\Fuzzphony\Core\Exception\InvalidDefinition $e) {
            self::assertSame(["more than 200000 rows"], $e->violations);
        }
    }

    public function testTwoUnrelatedPlacesThatAreTheSameForThePackAloneStayExact(): void
    {
        $this->write("id,name,kind,parent,valid_to\nx:a,Xx ker,canonical,,\nx:b,Xx,canonical,,\n");
        $result = $this->comparator()->compare('Xx ker', 'Xx');

        self::assertSame('exact', $result->level);
        self::assertSame(1.0, $result->similarity);
    }
}
