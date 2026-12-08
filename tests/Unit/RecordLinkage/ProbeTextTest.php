<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\RecordLinkage;

use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\RecordLinkage\Definition\ProfileLoader;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Lookup\Probe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProbeTextTest extends TestCase
{
    #[DataProvider('badText')]
    public function testAProbeValueWithInvalidUtf8OrANulByteIsAQueryError(string $value): void
    {
        $profile = ProfileLoader::fromArray('p', ['index' => 'i', 'locales' => ['hu'], 'compare' => ['name' => 'person_name'], 'block' => ['name']]);
        $this->expectException(InvalidQuery::class);
        $this->expectExceptionMessage('not valid UTF-8 text');
        Probe::of($profile, $profile->fields(), PackLoader::load(['hu']), ['name' => $value]);
    }

    /** @return iterable<string, array{string}> */
    public static function badText(): iterable
    {
        yield 'nul' => ["Kov\0cs"];
        yield 'invalid utf-8' => ["Kov\xC3\x28cs"];
    }
}
