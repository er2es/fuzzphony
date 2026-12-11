<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use App\Service\ConsolePlaceTool;
use App\Service\PlaceStore;
use App\Service\PlaceTool;
use Fuzzphony\Bundle\Command\LinkagePlacesCheckCommand;
use Fuzzphony\Bundle\Command\LinkagePlacesCompareCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__ . '/../../../demo/src/Service/ConsoleRunner.php';
require_once __DIR__ . '/../../../demo/src/Service/PlaceTool.php';
require_once __DIR__ . '/../../../demo/src/Service/ConsolePlaceTool.php';
require_once __DIR__ . '/../../../demo/src/Service/PlaceStore.php';

/** The demo's place editor: seeding from the shipped samples, validated atomic saves, the with / without comparison. */
final class PlaceStoreTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-places-' . bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/{,.}*', GLOB_BRACE) as $f) {
            if (is_file((string) $f)) {
                unlink((string) $f);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function store(bool $allowed = true): PlaceStore
    {
        return new PlaceStore($this->dir, __DIR__ . '/../../../demo', $allowed, $this->tool());
    }

    /** The PlaceTool the demo gets from the console, here straight from the two commands (same JSON, same defaults but for the paths). */
    private function tool(): PlaceTool
    {
        $dir = $this->dir;

        return new class ($dir) implements PlaceTool {
            public function __construct(private readonly string $dir) {}

            #[\Override]
            public function check(string $file): array
            {
                $tester = new CommandTester(new LinkagePlacesCheckCommand());
                $code = $tester->execute(['file' => $file, '--format' => 'json']);

                return ConsolePlaceTool::parseCheck($code, $tester->getDisplay());
            }

            #[\Override]
            public function compare(array $pairs): array
            {
                $tester = new CommandTester(new LinkagePlacesCompareCommand());
                $code = $tester->execute(['--pair' => array_map(static fn(array $p): string => $p[0] . '|' . $p[1], $pairs), '--locale' => ['hu', 'en'], '--path' => [$this->dir], '--format' => 'json']);

                return ConsolePlaceTool::parseCompare($code, $tester->getDisplay());
            }
        };
    }

    public function testSeedCopiesBothSamplesOnceAndKeepsAnEditedFile(): void
    {
        $store = $this->store();
        $store->seed();

        self::assertFileExists($this->dir . '/hu.places.csv');
        self::assertFileExists($this->dir . '/en.places.csv');
        self::assertSame([], $store->save('en', null, ['id' => 'x:one', 'name' => 'Oneville', 'kind' => 'canonical']));
        $store->seed();
        self::assertSame('Oneville', $store->rows('en')[count($store->rows('en')) - 1]['name']);
    }

    public function testSwitchedOffAndNoDirectoryWritesNothing(): void
    {
        $store = $this->store(false);
        $store->seed();

        self::assertFalse($store->allowed());
        self::assertDirectoryDoesNotExist($this->dir);
    }

    public function testSaveEditDeleteRoundTripChangesTheFingerprint(): void
    {
        $store = $this->store();
        $store->seed();
        $before = $store->gazetteer('en')['fingerprint'] ?? null;
        $count = count($store->rows('en'));

        self::assertSame([], $store->save('en', null, ['id' => 'at:linz', 'name' => 'Linz', 'kind' => 'canonical', 'parent' => 'at:styria']));
        self::assertCount($count + 1, $store->rows('en'));
        self::assertNotSame($before, $store->gazetteer('en')['fingerprint'] ?? null);
        self::assertSame([], $store->save('en', $count + 1, ['id' => 'at:linz', 'name' => 'Lentia', 'kind' => 'historical', 'valid_to' => '1000']));
        self::assertSame('Lentia', $store->rows('en')[$count]['name']);
        self::assertSame([], $store->delete('en', $count + 1));
        self::assertCount($count, $store->rows('en'));
        self::assertSame($before, $store->gazetteer('en')['fingerprint'] ?? null);
    }

    public function testAStaleFormChangesNothing(): void
    {
        $store = $this->store();
        $store->seed();
        $rows = $store->rows('en');
        $second = PlaceStore::stamp($rows[1]);
        $third = PlaceStore::stamp($rows[2]);

        self::assertSame([], $store->delete('en', 2, $second));
        // the third row is now the second: a form drawn before the delete still says "line 3 is row three"
        self::assertCount(1, $store->delete('en', 3, $third));
        self::assertCount(1, $store->save('en', 3, ['id' => 'at:x', 'name' => 'X', 'kind' => 'canonical'], $third));
        self::assertCount(count($rows) - 1, $store->rows('en'));
    }

    public function testInvalidInputIsRefusedAndTheFileStaysAsItWas(): void
    {
        $store = $this->store();
        $store->seed();
        $bytes = (string) file_get_contents($this->dir . '/en.places.csv');

        self::assertNotSame([], $store->save('en', null, ['id' => '', 'name' => 'X', 'kind' => 'canonical']));
        self::assertNotSame([], $store->save('en', null, ['id' => 'a:b', 'name' => 'X', 'kind' => 'bogus']));
        self::assertNotSame([], $store->save('en', null, ['id' => 'a:b', 'name' => 'X', 'kind' => 'alias', 'valid_to' => '19xx']));
        self::assertNotSame([], $store->save('en', null, ['id' => 'a:b', 'name' => "X\nY", 'kind' => 'alias']));
        self::assertNotSame([], $store->save('en', null, ['id' => 'at:vienna', 'name' => 'Vienna', 'kind' => 'canonical', 'parent' => 'at:vienna']), 'a cycle');
        self::assertNotSame([], $store->save('en', 9999, ['id' => 'a:b', 'name' => 'X', 'kind' => 'alias']));
        self::assertNotSame([], $store->delete('en', 9999));
        self::assertNotSame([], $store->save('xx', null, ['id' => 'a:b', 'name' => 'X', 'kind' => 'alias']));
        self::assertSame($bytes, (string) file_get_contents($this->dir . '/en.places.csv'));
        self::assertSame([], glob($this->dir . '/.*.tmp'), 'no temporary file is left');
        self::assertFalse(ConsolePlaceTool::parseCheck(0, 'garbage')['ok']);
        self::assertSame([], ConsolePlaceTool::parseCompare(1, '{}'));
    }

    public function testCompareShowsTheLevelWithAndWithoutTheGazetteer(): void
    {
        $store = $this->store();
        $store->seed();

        [$vienna, $pozsony] = $store->compare([['Vienna', 'Wien'], ['Pozsony', 'Bratislava']]);
        self::assertSame('exact', $vienna['with']['level']);
        self::assertSame('disagree', $vienna['without']['level']);
        self::assertSame('at:vienna', $vienna['a_id']);
        self::assertSame('exact', $pozsony['with']['level']);
        $store->save('en', null, ['id' => 'at:vienna', 'name' => 'Bécs', 'kind' => 'alias']);
        self::assertSame('exact', $store->compare([['Vienna', 'Bécs']])[0]['with']['level'], 'an edit is read by the next comparison');
        self::assertNull($store->compare([['Nowhere', 'Wien']])[0]['a_id']);
    }

    public function testResetRestoresTheSample(): void
    {
        $store = $this->store();
        $store->seed();
        $store->save('hu', null, ['id' => 'x:y', 'name' => 'Teszt', 'kind' => 'canonical']);

        self::assertSame([], $store->reset('hu'));
        self::assertFileEquals(__DIR__ . '/../../../src/RecordLinkage/Resources/places/hu.sample.csv', $this->dir . '/hu.places.csv');
        self::assertNotSame([], $store->reset('xx'));
    }
}
