<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Locale;

use Fuzzphony\Core\Exception\InvalidDefinition;

/**
 * @internal (experimental) Reads `<locale>.places.csv` (or `.php`, a list of row arrays) from the configured directories. CSV only, UTF-8 (BOM and CRLF
 * tolerated), header required; no includes. Limits: 20 MB and 200 000 rows per file.
 */
final class GazetteerLoader
{
    public const int MAX_BYTES = 20_000_000;
    public const int MAX_ROWS = 200_000;
    private const array COLUMNS = ['id', 'name', 'kind', 'parent', 'valid_to'];

    /** @var array<string, Gazetteer> parsed files by path, size and mtime (a long-running worker re-reads a changed file, a command parses each once) */
    private static array $cache = [];

    /**
     * @param list<string> $paths directories; empty = no gazetteer (null)
     * @param list<string> $locales
     */
    public static function load(array $paths, array $locales): ?Gazetteer
    {
        $found = [];
        foreach ($paths as $dir) {
            foreach ($locales as $locale) {
                foreach (self::files($dir, $locale) as $file) {
                    $found[] = self::read($file);
                }
            }
        }

        return $found === [] ? null : Gazetteer::merge(...$found);
    }

    /** @return list<string> the existing files of a locale in a directory */
    public static function files(string $dir, string $locale): array
    {
        $base = rtrim($dir, '/\\') . '/' . $locale . '.places.';

        return array_values(array_filter([$base . 'csv', $base . 'php'], is_file(...)));
    }

    /** @throws InvalidDefinition */
    public static function read(string $file): Gazetteer
    {
        $key = $file . '|' . (int) @filesize($file) . '|' . (int) @filemtime($file);

        return self::$cache[$key] ??= self::parse($file);
    }

    private static function parse(string $file): Gazetteer
    {
        $size = @filesize($file);
        if ($size === false || $size > self::MAX_BYTES) {
            throw new InvalidDefinition('gazetteer ' . $file, [sprintf('the file is unreadable or larger than %d bytes', self::MAX_BYTES)]);
        }
        if (str_ends_with($file, '.php')) {
            $data = (static fn(): mixed => require $file)();
            if (!is_array($data) || !array_is_list($data) || count($data) > self::MAX_ROWS) {
                throw new InvalidDefinition('gazetteer ' . $file, [sprintf('the file must return a list of at most %d rows', self::MAX_ROWS)]);
            }

            return Gazetteer::fromRows(array_map(static fn(mixed $r): array => is_array($r) ? $r : [], $data), basename($file));
        }

        return Gazetteer::fromRows(self::csv($file), basename($file));
    }

    /** @return list<array<string, string>> */
    private static function csv(string $file): array
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new InvalidDefinition('gazetteer ' . $file, ['the file cannot be opened']);
        }
        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            if (is_array($header) && isset($header[0])) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            }
            $columns = is_array($header) ? array_map(static fn(?string $c): string => strtolower(trim((string) $c)), $header) : [];
            $unknown = array_diff($columns, self::COLUMNS);
            $missing = array_diff(['id', 'name', 'kind'], $columns);
            if ($unknown !== [] || $missing !== []) {
                throw new InvalidDefinition('gazetteer ' . $file, [sprintf('the header must be %s (parent, valid_to optional)', implode(',', self::COLUMNS))]);
            }
            $rows = [];
            while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($line === [null]) {
                    continue; // a blank line
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw new InvalidDefinition('gazetteer ' . $file, [sprintf('more than %d rows', self::MAX_ROWS)]);
                }
                $row = [];
                foreach ($columns as $i => $column) {
                    $row[$column] = $line[$i] ?? '';
                }
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }
}
