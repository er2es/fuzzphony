<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../demo/src/Service/UiLocale.php';

/** The demo's interface language: how a request picks one (the `lang` parameter, then Accept-Language, then English) and the address of the footer's switch. */
final class UiLocaleTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, string}> */
    public static function resolutions(): iterable
    {
        yield 'the parameter wins over the header' => ['hu', 'en-US,en;q=0.9', 'hu'];
        yield 'an unknown parameter falls to the header' => ['de', 'hu;q=0.8,en;q=0.5', 'hu'];
        yield 'no header, no parameter' => [null, null, 'en'];
        yield 'an empty header' => [null, '', 'en'];
        yield 'a Hungarian browser' => [null, 'hu-HU,hu;q=0.9,en-US;q=0.8,en;q=0.7', 'hu'];
        yield 'English first' => [null, 'en-GB,hu;q=0.5', 'en'];
        yield 'the higher q wins, not the first' => [null, 'en;q=0.3, hu;q=0.9', 'hu'];
        yield 'equal q: the first' => [null, 'hu, en', 'hu'];
        yield 'an unsupported language only' => [null, 'de-DE,de;q=0.9', 'en'];
        yield 'upper case' => [null, 'HU-hu', 'hu'];
        yield 'q=0 is not wanted' => [null, 'hu;q=0, en;q=0.1', 'en'];
        yield 'garbage' => [null, ';;,,q=', 'en'];
    }

    #[DataProvider('resolutions')]
    public function testResolve(?string $param, ?string $header, string $expected): void
    {
        self::assertSame($expected, \App\Service\UiLocale::resolve($param, $header));
    }

    public function testWithLangSetsOrReplacesTheParameterAndKeepsTheRest(): void
    {
        self::assertSame('/?lang=hu', \App\Service\UiLocale::withLang('/', 'hu'));
        self::assertSame('/?q=mouse&category=Mice&lang=hu', \App\Service\UiLocale::withLang('/?q=mouse&category=Mice', 'hu'));
        self::assertSame('/linkage?view=review&lang=en', \App\Service\UiLocale::withLang('/linkage?view=review&lang=hu', 'en'));
        self::assertSame('/linkage/places?locale=en&lang=hu', \App\Service\UiLocale::withLang('/linkage/places?locale=en#pl-form', 'hu'));
    }

    public function testEveryLocaleHasAName(): void
    {
        self::assertSame(['en', 'hu'], array_keys(\App\Service\UiLocale::LOCALES));
        self::assertArrayHasKey(\App\Service\UiLocale::DEFAULT, \App\Service\UiLocale::LOCALES);
    }
}
