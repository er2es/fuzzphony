<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Locale;

use Fuzzphony\Core\Exception\InvalidDefinition;

/** @internal Loads and merges locale packs: the shipped `Resources/locale/<name>.php`, optionally overridden by a file of the same name in extra paths. */
final class PackLoader
{
    /**
     * @param list<string> $locales first = default (scalar settings come from it)
     * @param list<string> $extraPaths directories whose `<name>.php` extends/overrides the shipped pack (entries there win)
     * @param list<string> $gazetteerPaths directories with `<locale>.places.csv` (opt-in; empty = no gazetteer, the pack is exactly the shipped one)
     */
    public static function load(array $locales, array $extraPaths = [], array $gazetteerPaths = []): LocalePack
    {
        if ($locales === []) {
            throw new InvalidDefinition('locale packs', ['at least one locale is required']);
        }
        $packs = [];
        foreach ($locales as $locale) {
            if (preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', $locale) !== 1) {
                throw new InvalidDefinition('locale pack ' . $locale, ['a locale is a code like "hu" or "en_US"']);
            }
            $found = [];
            foreach ([...$extraPaths, __DIR__ . '/../Resources/locale'] as $dir) {
                $file = rtrim($dir, '/\\') . '/' . $locale . '.php';
                if (is_file($file)) {
                    $found[] = LocalePack::fromArray($locale, self::read($file, $locale));
                }
            }
            if ($found === []) {
                throw new InvalidDefinition('locale pack ' . $locale, ['no pack file found']);
            }
            $packs[] = LocalePack::merge(...$found);
        }

        $pack = LocalePack::merge(...$packs);

        return $gazetteerPaths === [] ? $pack : $pack->withGazetteer(GazetteerLoader::load($gazetteerPaths, $locales));
    }

    /** @return array<array-key, mixed> */
    private static function read(string $file, string $locale): array
    {
        $data = (static fn(): mixed => require $file)();
        if (!is_array($data)) {
            throw new InvalidDefinition('locale pack ' . $locale, ['the file must return an array']);
        }

        return $data;
    }
}
