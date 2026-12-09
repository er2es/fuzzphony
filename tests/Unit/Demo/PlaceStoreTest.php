<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use App\Service\PlaceStore;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../demo/src/Service/PlaceStore.php';

/** The demo's place editor: seeding from the shipped samples, validated atomic saves, the with / without comparison. */
final class PlaceStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-places-' . bin2hex(random_bytes(4));
    }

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
        return new PlaceStore($this->dir, __DIR__ . '/../../../demo', $allowed);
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
        $before = $store->gazetteer('en')?->fingerprint();
        $count = count($store->rows('en'));

        self::assertSame([], $store->save('en', null, ['id' => 'at:linz', 'name' => 'Linz', 'kind' => 'canonical', 'parent' => 'at:styria']));
        self::assertCount($count + 1, $store->rows('en'));
        self::assertNotSame($before, $store->gazetteer('en')?->fingerprint());
        self::assertSame([], $store->save('en', $count + 1, ['id' => 'at:linz', 'name' => 'Lentia', 'kind' => 'historical', 'valid_to' => '1000']));
        self::assertSame('Lentia', $store->rows('en')[$count]['name']);
        self::assertSame([], $store->delete('en', $count + 1));
        self::assertCount($count, $store->rows('en'));
        self::assertSame($before, $store->gazetteer('en')?->fingerprint());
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
        self::assertSame([], array_filter((array) glob($this->dir . '/.*.tmp')), 'no temporary file is left');
    }

    public function testCompareShowsTheLevelWithAndWithoutTheGazetteer(): void
    {
        $store = $this->store();
        $store->seed();

        $vienna = $store->compare('Vienna', 'Wien');
        self::assertSame('exact', $vienna['with']);
        self::assertSame('disagree', $vienna['without']);
        self::assertSame('at:vienna', $vienna['idA']);
        $pozsony = $store->compare('Pozsony', 'Bratislava');
        self::assertSame('exact', $pozsony['with']);
        $store->save('en', null, ['id' => 'at:vienna', 'name' => 'Bécs', 'kind' => 'alias']);
        self::assertSame('exact', $store->compare('Vienna', 'Bécs')['with'], 'an edit is read by the next comparison');
        self::assertNull($store->compare('Nowhere', 'Wien')['idA']);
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
