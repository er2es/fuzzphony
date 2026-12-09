<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use App\Service\Examples;
use App\Service\Languages;
use App\Service\SettingHelp;
use App\Service\TuneDefaults;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../demo/src/Service/TuneDefaults.php';
require_once __DIR__ . '/../../../demo/src/Service/SettingHelp.php';
require_once __DIR__ . '/../../../demo/src/Service/Examples.php';
require_once __DIR__ . '/../../../demo/src/Service/Languages.php';

/** The Tune page's reset buttons and configuration-key links, and the Languages page's "not matched" examples (their outcome is measured in CjkDemoLimitsTest). */
final class TuneControlsTest extends TestCase
{
    public function testTheResetValuesAreTheOnesThePlaygroundStartsFrom(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../demo/src/Twig/Components/Playground.php');
        foreach (array_keys(TuneDefaults::VALUES) as $control) {
            self::assertMatchesRegularExpression('/\$' . $control . ' = TuneDefaults::VALUES\[\'' . $control . '\'\];/', $source, $control . ' starts from the same constant the reset writes');
        }
    }

    public function testAControlIsResetOnlyWhileItDiffers(): void
    {
        self::assertTrue(TuneDefaults::isDefault('text', 1));
        self::assertTrue(TuneDefaults::isDefault('minScore', 0.1 + 0.9 - 0.99));
        self::assertFalse(TuneDefaults::isDefault('boost', 0.05));
        self::assertTrue(TuneDefaults::isDefault('fuzzyMode', 'fallback'));
        self::assertFalse(TuneDefaults::isDefault('fuzzyMode', 'never'));
        self::assertTrue(TuneDefaults::isDefault('similarityByLength', true));
        self::assertFalse(TuneDefaults::isDefault('exactCounts', true));
        self::assertFalse(TuneDefaults::isDefault('nothing', 1), 'a name that is not a control is never a default');
        self::assertFalse(TuneDefaults::has('query'));
    }

    public function testEveryConfigurationKeyShownIsInTheRankingDocumentation(): void
    {
        $docs = (string) file_get_contents(__DIR__ . '/../../../docs/ranking.md');
        $help = new SettingHelp();
        foreach (SettingHelp::configKeys() as $control) {
            $entry = $help->get($control);
            self::assertNotNull($entry, $control);
            self::assertNotNull($entry['config']);
            self::assertStringStartsWith('https://github.com/er2es/fuzzphony/blob/main/docs/ranking.md#', (string) $entry['url']);
            $anchor = substr((string) $entry['url'], strpos((string) $entry['url'], '#') + 1);
            self::assertMatchesRegularExpression('/^#+ ' . $anchor . '\b/mi', $docs, $control . ' links to a heading that exists');
            $path = explode('.', explode(':', $entry['config'])[0]);
            self::assertStringContainsString(implode('.', array_slice($path, 1)), $docs, $control . ': the key is in docs/ranking.md');
        }
    }

    public function testTheNotMatchedPresetsOfTheCjkLanguagesComeFromTheMeasuredExamples(): void
    {
        foreach (['ja', 'zh', 'ko'] as $code) {
            $queries = array_column(array_filter(Languages::LANGUAGES[$code]['presets'], static fn(array $p): bool => str_ends_with($p['kind'], 'not matched')), 'q');
            self::assertSame(array_values(Examples::CJK_LIMITS[$code]), $queries, $code);
        }
    }
}
