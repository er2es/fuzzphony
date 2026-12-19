<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../demo/src/Service/UiLocale.php';

/** The demo's interface language: how a request picks one (the `hl` parameter, then Accept-Language, then English) and the address of the footer's switch. */
final class UiLocaleTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, string}> */
    public static function resolutions(): iterable
    {
        yield 'the parameter wins over the header' => ['en', 'hu', 'en'];
        yield 'the parameter' => ['hu', null, 'hu'];
        yield 'the saved choice sent by the page' => [null, 'hu', 'hu'];
        yield 'an unknown parameter falls to the header' => ['de', 'hu', 'hu'];
        yield 'nothing: English' => [null, null, 'en'];
        yield 'an unknown header: English' => [null, 'de', 'en'];
        yield 'an empty header: English' => [null, '', 'en'];
    }

    #[DataProvider('resolutions')]
    public function testResolve(?string $param, ?string $header, string $expected): void
    {
        self::assertSame($expected, \App\Service\UiLocale::resolve($param, $header));
    }

    public function testTheBrowsersAcceptLanguageIsNotAnInput(): void
    {
        self::assertSame('en', \App\Service\UiLocale::DEFAULT);
        self::assertSame('X-Fuzzphony-Lang', \App\Service\UiLocale::HEADER);
        self::assertStringNotContainsString("Accept-Language')", (string) file_get_contents(__DIR__ . '/../../../demo/src/EventListener/UiLocaleListener.php'));
    }

    public function testWithLangSetsOrReplacesTheParameterAndKeepsTheRest(): void
    {
        self::assertSame('/?hl=hu', \App\Service\UiLocale::withLang('/', 'hu'));
        self::assertSame('/?q=mouse&category=Mice&hl=hu', \App\Service\UiLocale::withLang('/?q=mouse&category=Mice', 'hu'));
        self::assertSame('/linkage?view=review&hl=en', \App\Service\UiLocale::withLang('/linkage?view=review&hl=hu', 'en'));
        self::assertSame('/linkage/places?locale=en&hl=hu', \App\Service\UiLocale::withLang('/linkage/places?locale=en#pl-form', 'hu'));
    }

    public function testEveryLocaleHasAName(): void
    {
        self::assertSame(['en', 'hu'], array_keys(\App\Service\UiLocale::LOCALES));
        self::assertArrayHasKey(\App\Service\UiLocale::DEFAULT, \App\Service\UiLocale::LOCALES);
    }
}
