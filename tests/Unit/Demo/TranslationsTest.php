<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Unit\Demo;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/../../../demo/src/Service/UiLocale.php';

/** The demo's two interface catalogues (demo/translations): the same keys, the same placeholders, and every key the templates and scripts ask for exists. */
final class TranslationsTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../demo/';

    /** @return array<string, string> dotted key => text */
    private static function catalogue(string $locale): array
    {
        $out = [];
        /** @var \Closure(array<array-key, mixed>, string): void $walk */
        $walk = static function (array $node, string $prefix) use (&$walk, &$out): void {
            foreach ($node as $key => $value) {
                $path = $prefix . $key;
                if (\is_array($value)) {
                    $walk($value, $path . '.');
                } elseif (\is_scalar($value)) {
                    $out[$path] = (string) $value;
                }
            }
        };
        $parsed = Yaml::parseFile(self::DIR . 'translations/messages.' . $locale . '.yaml');
        self::assertIsArray($parsed);
        $walk($parsed, '');

        return $out;
    }

    public function testEveryKeyOfEnglishIsInHungarianAndTheOtherWayRound(): void
    {
        $en = array_keys(self::catalogue('en'));
        $hu = array_keys(self::catalogue('hu'));
        self::assertSame([], array_values(array_diff($en, $hu)), 'in en, missing in hu');
        self::assertSame([], array_values(array_diff($hu, $en)), 'in hu, missing in en');
    }

    public function testNoTextIsEmptyAndThePlaceholdersAgree(): void
    {
        $en = self::catalogue('en');
        foreach (self::catalogue('hu') as $key => $text) {
            self::assertNotSame('', trim($text), $key . ' (hu) is empty');
            self::assertNotSame('', trim($en[$key]), $key . ' (en) is empty');
            preg_match_all('/%[a-zA-Z]+%/', $en[$key], $a);
            preg_match_all('/%[a-zA-Z]+%/', $text, $b);
            $a = array_unique($a[0]);
            $b = array_unique($b[0]);
            sort($a);
            sort($b);
            self::assertSame($a, $b, $key . ': the placeholders of en and hu differ');
        }
    }

    public function testEveryKeyUsedByATemplateOrAScriptExists(): void
    {
        $en = self::catalogue('en');
        foreach (self::literalKeys() as $key => $file) {
            self::assertArrayHasKey($key, $en, $key . ' is asked for in ' . $file);
        }
        foreach (\App\Service\UiLocale::JS_KEYS as $key) {
            self::assertArrayHasKey('js.' . $key, $en, 'js.' . $key . ' is in UiLocale::JS_KEYS');
        }
    }

    public function testNoKeyIsDeadWeight(): void
    {
        $used = self::literalKeys();
        $dynamic = ['nav.pages_under.', 'nav.pages_linkage.', 'error.status_', 'shortcuts.'];
        foreach (array_keys(self::catalogue('en')) as $key) {
            if (str_starts_with($key, 'js.') && \in_array(substr($key, 3), \App\Service\UiLocale::JS_KEYS, true)) {
                continue;
            }
            $built = array_filter($dynamic, static fn(string $p): bool => str_starts_with($key, $p));
            self::assertTrue(isset($used[$key]) || $built !== [], $key . ' is in the catalogue but nothing asks for it');
        }
    }

    public function testTheLanguageSwitchIsInTheBaseTemplate(): void
    {
        $base = (string) file_get_contents(self::DIR . 'templates/base.html.twig');
        self::assertStringContainsString('<html lang="{{ app.request.locale }}">', $base);
        self::assertStringContainsString('data-lang-code-param', $base);
        self::assertStringNotContainsString('document.cookie', $base);
    }

    /** @return array<string, string> key => the file that asks for it ('a.b'|trans in templates, 'js.x' in the scripts' strings) */
    private static function literalKeys(): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::DIR . 'templates', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'twig') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/\'([a-z_]+(?:\.[a-z_]+)+)\'\|trans/', $source, $m) > 0) {
                foreach ($m[1] as $key) {
                    $found[$key] = $file->getFilename();
                }
            }
        }

        return $found;
    }
}
