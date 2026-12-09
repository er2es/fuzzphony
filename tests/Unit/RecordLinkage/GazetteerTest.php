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

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-gaz-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        copy(__DIR__ . '/../../../src/RecordLinkage/Resources/places/hu.sample.csv', $this->dir . '/hu.places.csv');
    }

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
        $plain = (new PlaceComparator(PackLoader::load(['hu'])))->compare($a, $b);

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
        self::assertNull((new PlaceParser(PackLoader::load(['hu'])))->id('Budapest'));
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

    public function testFileLimitsAndHeaderAndPhpForm(): void
    {
        $rejected = 0;
        foreach (["id,name
x,y
", "id,name,kind,extra
x,y,alias,z
", str_repeat('x', GazetteerLoader::MAX_BYTES + 1)] as $bad) {
            try {
                GazetteerLoader::read($this->write($bad));
            } catch (InvalidDefinition) {
                ++$rejected;
            }
        }
        self::assertSame(3, $rejected);
        unlink($this->dir . '/hu.places.csv');
        file_put_contents($this->dir . '/hu.places.php', "<?php return [['id' => 'a', 'name' => 'Aa', 'kind' => 'canonical']];");
        self::assertSame('a', GazetteerLoader::load([$this->dir], ['hu'])?->canonical('aa'));
        unlink($this->dir . '/hu.places.php');
        self::assertNull(GazetteerLoader::load([$this->dir], ['hu']));
        file_put_contents($this->dir . '/hu.places.php', '<?php return 5;');
        $this->expectException(InvalidDefinition::class);
        GazetteerLoader::read($this->dir . '/hu.places.php');
    }

    public function testMergeFirstWinsAndFingerprintTracksContent(): void
    {
        $a = Gazetteer::fromRows([['id' => 'a', 'name' => 'Xx', 'kind' => 'canonical']], 'a');
        $b = Gazetteer::fromRows([['id' => 'b', 'name' => 'Xx', 'kind' => 'canonical']], 'b');

        self::assertSame('a', Gazetteer::merge($a, $b)->canonical('xx'));
        self::assertNotSame($a->fingerprint(), $b->fingerprint());
        self::assertSame($a->fingerprint(), Gazetteer::fromRows([['id' => 'a', 'name' => 'XX', 'kind' => 'alias']], 'a')->fingerprint());
    }
}
