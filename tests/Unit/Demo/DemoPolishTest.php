<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use PHPUnit\Framework\TestCase;

/** The demo's design tokens, accessibility media queries, unified states and style guide (1.2.2): source-level guards, the browser checks are demo/tools/flows.mjs and contrast.mjs. */
final class DemoPolishTest extends TestCase
{
    private static function demo(string $file): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../demo/' . $file);
    }

    public function testTheStylesheetHasTokensAndTheThreeUserPreferences(): void
    {
        $css = self::demo('assets/styles/app.css');
        foreach (['--space-4', '--text-md', '--focus-width', '--focus-halo', '--border', '--radius-pill'] as $token) {
            self::assertStringContainsString($token . ':', $css);
        }
        self::assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
        self::assertMatchesRegularExpression('/prefers-reduced-motion: reduce\)\s*\{\s*\*, \*::before, \*::after \{ animation: none !important; transition: none !important/', $css);
        self::assertStringContainsString('@media (forced-colors: active)', $css);
        self::assertStringContainsString('@media print', $css);
    }

    public function testOneErrorTemplateCoversTheFourStatuses(): void
    {
        $twig = self::demo('templates/bundles/TwigBundle/Exception/error.html.twig');
        self::assertStringContainsString("known = [403, 404, 429, 500]", $twig);
        $en = (string) file_get_contents(__DIR__ . '/../../../demo/translations/messages.en.yaml');
        foreach (['403', '404', '429', '500'] as $status) {
            self::assertStringContainsString('status_' . $status . '_title:', $en);
        }
        self::assertStringContainsString('_state.html.twig', $twig);
    }

    public function testTheStyleGuideIsInTheUnderTheHoodMenuAndNotInTheMainNavigation(): void
    {
        $base = self::demo('templates/base.html.twig');
        self::assertSame(1, substr_count($base, "'styleguide']"));
        self::assertSame(0, substr_count($base, "path('styleguide')"));
        self::assertStringContainsString('styleguide: Style guide', (string) file_get_contents(__DIR__ . '/../../../demo/translations/messages.en.yaml'));
        self::assertStringContainsString("'/styleguide'", self::demo('src/Controller/StyleguideController.php'));
    }

    public function testTheSlowPagesLoadTheirHeavyPartInALazyFrame(): void
    {
        foreach (['Analytics' => 'analytics-data', 'Relevance' => 'relevance-data', 'Linkage' => 'linkage-data'] as $controller => $frame) {
            self::assertStringContainsString("'Turbo-Frame') !== '" . $frame . "'", self::demo('src/Controller/' . $controller . 'Controller.php'));
        }
        self::assertStringContainsString('loading="lazy"', self::demo('templates/_lazy_open.html.twig'));
        self::assertStringContainsString('<noscript>', self::demo('templates/_lazy_open.html.twig'));
    }

    public function testTheRefusalsShareOneTextStyle(): void
    {
        foreach (['Erp', 'LinkageLive', 'LinkagePlaces', 'Synonyms'] as $controller) {
            self::assertMatchesRegularExpression('/Too many \w+: the demo allows a few a minute\. Try again in a moment\./', self::demo('src/Controller/' . $controller . 'Controller.php'));
        }
    }
}
