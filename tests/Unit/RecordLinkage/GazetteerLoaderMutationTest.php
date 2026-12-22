<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Locale\GazetteerLoader;
use PHPUnit\Framework\TestCase;

/** The loader's parse cache, its limits and the exact words of its refusals. */
final class GazetteerLoaderMutationTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fz-gl-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*') as $f) {
            unlink((string) $f);
        }
        rmdir($this->dir);
    }

    private function file(string $name, string $content, ?int $mtime = null): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);
        if ($mtime !== null) {
            touch($path, $mtime);
        }

        return $path;
    }

    private static function failure(string $path): InvalidDefinition
    {
        try {
            GazetteerLoader::read($path);
        } catch (InvalidDefinition $e) {
            return $e;
        }
        self::fail('no InvalidDefinition');
    }

    public function testTwoDifferentFilesOfTheSameSizeAndAgeAreNotTheSameParse(): void
    {
        $one = $this->file('one.csv', "id,name,kind\n1,Aaa,canonical\n", 1_000_000);
        $two = $this->file('two.csv', "id,name,kind\n2,Bbb,canonical\n", 1_000_000);

        self::assertSame('1', GazetteerLoader::read($one)->canonical('aaa'));
        self::assertSame('2', GazetteerLoader::read($two)->canonical('bbb'));
        self::assertNull(GazetteerLoader::read($two)->canonical('aaa'));
    }

    public function testAnEditThatKeepsTheSizeIsReadAgainWhenTheTimeChanged(): void
    {
        $path = $this->file('edit.csv', "id,name,kind\n1,Aaa,canonical\n", 1_000_000);
        self::assertSame('1', GazetteerLoader::read($path)->canonical('aaa'));

        $this->file('edit.csv', "id,name,kind\n2,Bbb,canonical\n", 2_000_000);

        self::assertNull(GazetteerLoader::read($path)->canonical('aaa'));
        self::assertSame('2', GazetteerLoader::read($path)->canonical('bbb'));
    }

    public function testAnEditInTheSameSecondIsSeenThroughTheContent(): void
    {
        $path = $this->file('fresh.csv', "id,name,kind\n1,Aaa,canonical\n");
        $time = (int) filemtime($path);
        self::assertSame('1', GazetteerLoader::read($path)->canonical('aaa'));

        $this->file('fresh.csv', "id,name,kind\n2,Bbb,canonical\n", $time);

        self::assertSame('2', GazetteerLoader::read($path)->canonical('bbb'));
    }

    public function testAMissingFileIsRefusedWithItsPath(): void
    {
        $path = $this->dir . '/missing.csv';

        $e = self::failure($path);

        self::assertSame('gazetteer ' . $path, $e->index);
        self::assertSame(['the file is unreadable or larger than 20000000 bytes'], $e->violations);
    }

    public function testAFileOfExactlyTheLimitIsReadAndOneByteMoreIsRefused(): void
    {
        $head = "id,name,kind\n1,";
        $tail = ",canonical\n";
        $path = $this->file('limit.csv', $head . str_repeat('a', GazetteerLoader::MAX_BYTES - strlen($head) - strlen($tail)) . $tail, 1_000_000);
        self::assertSame(GazetteerLoader::MAX_BYTES, filesize($path));

        self::assertSame(1, GazetteerLoader::read($path)->rows);

        $over = $this->file('over.csv', $head . str_repeat('a', GazetteerLoader::MAX_BYTES - strlen($head) - strlen($tail) + 1) . $tail, 1_000_000);
        self::assertSame(['the file is unreadable or larger than 20000000 bytes'], self::failure($over)->violations);
    }

    public function testTheHeaderIsReadCaseAndSpaceInsensitivelyAndAByteOrderMarkIsDropped(): void
    {
        $path = $this->file('header.csv', "\xEF\xBB\xBF ID , Name,KIND ,Parent\r\n1,Aaa,canonical,2\r\n2,Bbb,canonical,\r\n", 1_000_000);

        $g = GazetteerLoader::read($path);

        self::assertSame('1', $g->canonical('aaa'));
        self::assertSame(['2'], $g->ancestors('1'));
    }

    public function testAHeaderWithoutTheIdColumnIsRefusedWithTheExpectedHeader(): void
    {
        $path = $this->file('noid.csv', "name,kind,parent\nAaa,canonical,\n", 1_000_000);

        $e = self::failure($path);

        self::assertSame('gazetteer ' . $path, $e->index);
        self::assertSame(['the header must be id,name,kind,parent,valid_to (parent, valid_to optional; each column once)'], $e->violations);
    }

    public function testMoreRowsThanTheLimitAreRefused(): void
    {
        $path = $this->file('many.csv', "id,name,kind\n" . str_repeat("1,Aaa,canonical\n", GazetteerLoader::MAX_ROWS + 1), 1_000_000);

        $e = self::failure($path);

        self::assertSame('gazetteer ' . $path, $e->index);
        self::assertSame(['more than 200000 rows'], $e->violations);
    }
}
