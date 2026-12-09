<?php

declare(strict_types=1);

namespace App\Service;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Locale\Gazetteer;
use Fuzzphony\RecordLinkage\Locale\GazetteerLoader;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Parse\PlaceParser;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The demo's place gazetteer (experimental, opt-in): one `<locale>.places.csv` per locale in a directory this demo manages (DEMO_PLACES_DIR, the
 * `places` volume of the compose stack, read by php, worker and init), seeded from the shipped samples (`src/RecordLinkage/Resources/places`).
 * It is what `fuzzphony.linkage.gazetteer_paths` points at, so an edit here changes the gazetteer fingerprint of the person profile: weights trained
 * before it are stale until the profile is re-trained. A save is validated by the library's own loader (a malformed file is never written) and
 * replaced atomically. Writes follow DEMO_ALLOW_PLACES (off on a public bind).
 */
final class PlaceStore
{
    /** The locales of the demo's person profile that have a sample. */
    public const array LOCALES = ['hu' => 'Hungarian', 'en' => 'English'];

    public const array COLUMNS = ['id', 'name', 'kind', 'parent', 'valid_to'];

    /** Rows per file the demo accepts (the library allows 200 000; a demo list stays small). */
    public const int MAX_ROWS = 2000;

    private const int MAX_FIELD = 120;

    /** @var array{LocalePack, PlaceComparator, PlaceComparator, PlaceParser}|null the comparators of this request, dropped by a save */
    private ?array $built = null;

    public function __construct(
        #[Autowire('%app.places_dir%')] private readonly string $dir,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%env(demoflag:DEMO_ALLOW_PLACES)%')] private readonly bool $allowed = false,
    ) {}

    public function allowed(): bool
    {
        return $this->allowed;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function file(string $locale): string
    {
        return rtrim($this->dir, '/\\') . '/' . $locale . '.places.csv';
    }

    /** Copies the shipped samples where a locale has no file yet (a stack's init does it with `cp -n`; this covers a plain `php -S`). */
    public function seed(): void
    {
        if (!$this->allowed && !is_dir($this->dir)) {
            return; // nothing may be written, and nothing is read from here either
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            return;
        }
        foreach (array_keys(self::LOCALES) as $locale) {
            $sample = dirname($this->projectDir) . '/src/RecordLinkage/Resources/places/' . $locale . '.sample.csv';
            if (!is_file($this->file($locale)) && is_file($sample)) {
                @copy($sample, $this->file($locale));
            }
        }
    }

    /** @return list<array{id: string, name: string, kind: string, parent: string, valid_to: string}> */
    public function rows(string $locale): array
    {
        $file = $this->file($locale);
        $handle = is_file($file) ? @fopen($file, 'rb') : false;
        if ($handle === false) {
            return [];
        }
        $rows = [];
        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            $columns = is_array($header) ? array_map(static fn(?string $c): string => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))), $header) : [];
            while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($line === [null]) {
                    continue;
                }
                $row = array_fill_keys(self::COLUMNS, '');
                foreach ($columns as $i => $column) {
                    if (in_array($column, self::COLUMNS, true)) {
                        $row[$column] = (string) ($line[$i] ?? '');
                    }
                }
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    /** The loaded gazetteer of a locale's file (warnings, fingerprint), null when there is no file or it does not load. */
    public function gazetteer(string $locale): ?Gazetteer
    {
        try {
            return is_file($this->file($locale)) ? GazetteerLoader::read($this->file($locale)) : null;
        } catch (InvalidDefinition) {
            return null;
        }
    }

    /**
     * Adds a row (`$line` null) or replaces the row at the 1-based data line `$line`.
     *
     * @param array<string, mixed> $input
     *
     * @return list<string> what is wrong; empty when it was saved
     */
    public function save(string $locale, ?int $line, array $input): array
    {
        $row = self::clean($input);
        if (is_string($row)) {
            return [$row];
        }
        $rows = $this->rows($locale);
        if ($line === null) {
            $rows[] = $row;
        } elseif (isset($rows[$line - 1])) {
            $rows[$line - 1] = $row;
        } else {
            return ['There is no such row.'];
        }

        return $this->write($locale, $rows);
    }

    /** @return list<string> */
    public function delete(string $locale, int $line): array
    {
        $rows = $this->rows($locale);
        if (!isset($rows[$line - 1])) {
            return ['There is no such row.'];
        }
        unset($rows[$line - 1]);

        return $this->write($locale, array_values($rows));
    }

    /** Puts the shipped sample back (the same atomic write). @return list<string> */
    public function reset(string $locale): array
    {
        $sample = dirname($this->projectDir) . '/src/RecordLinkage/Resources/places/' . $locale . '.sample.csv';
        if (!isset(self::LOCALES[$locale]) || !is_file($sample)) {
            return ['The sample is not available.'];
        }
        $text = (string) file_get_contents($sample);

        return $this->replace($locale, $text);
    }

    /**
     * Compares two places as the person profile would, with and without the gazetteer.
     *
     * @return array{with: string, without: string, withSimilarity: float, withoutSimilarity: float, idA: ?string, idB: ?string, labelA: ?string, labelB: ?string}
     */
    public function compare(string $a, string $b): array
    {
        $this->built ??= $this->build();
        [$with, $withComparator, $withoutComparator, $parser] = $this->built;
        $on = $withComparator->compare($a, $b);
        $off = $withoutComparator->compare($a, $b);
        $gazetteer = $with->gazetteer;
        $idA = $parser->id($a);
        $idB = $parser->id($b);

        return [
            'with' => $on->level, 'without' => $off->level, 'withSimilarity' => round($on->similarity, 3), 'withoutSimilarity' => round($off->similarity, 3),
            'idA' => $idA, 'idB' => $idB,
            'labelA' => $idA !== null && $gazetteer !== null ? $gazetteer->label($idA) : null,
            'labelB' => $idB !== null && $gazetteer !== null ? $gazetteer->label($idB) : null,
        ];
    }

    /** @return array{LocalePack, PlaceComparator, PlaceComparator, PlaceParser} */
    private function build(): array
    {
        $locales = array_keys(self::LOCALES);
        $with = PackLoader::load($locales, [], [$this->dir]);

        return [$with, new PlaceComparator($with), new PlaceComparator(PackLoader::load($locales)), new PlaceParser($with)];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{id: string, name: string, kind: string, parent: string, valid_to: string}|string the cleaned row, or what is wrong
     */
    private static function clean(array $input): array|string
    {
        $row = [];
        foreach (self::COLUMNS as $column) {
            $value = $input[$column] ?? '';
            $row[$column] = is_string($value) ? trim($value) : '';
            if (mb_strlen($row[$column]) > self::MAX_FIELD) {
                return sprintf('%s is longer than %d characters.', $column, self::MAX_FIELD);
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $row[$column]) === 1) {
                return sprintf('%s holds a control character.', $column);
            }
        }
        if ($row['id'] === '' || $row['name'] === '') {
            return 'The id and the name are required.';
        }

        return $row;
    }

    /**
     * @param list<array<string, string>> $rows
     *
     * @return list<string>
     */
    private function write(string $locale, array $rows): array
    {
        if (count($rows) > self::MAX_ROWS) {
            return [sprintf('The demo keeps at most %d rows per locale.', self::MAX_ROWS)];
        }
        $out = fopen('php://temp', 'w+b');
        if ($out === false) {
            return ['Could not prepare the file.'];
        }
        fputcsv($out, self::COLUMNS, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(static fn(string $c): string => $row[$c] ?? '', self::COLUMNS), ',', '"', '');
        }
        rewind($out);
        $text = (string) stream_get_contents($out);
        fclose($out);

        return $this->replace($locale, $text);
    }

    /** Validates the text with the library's loader (a temporary file next to the real one), then renames it over the real one. @return list<string> */
    private function replace(string $locale, string $text): array
    {
        if (!isset(self::LOCALES[$locale])) {
            return ['Unknown locale.'];
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            return ['The places directory is not writable.'];
        }
        $tmp = $this->dir . '/.' . $locale . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $text, LOCK_EX) === false) {
            return ['The places directory is not writable.'];
        }
        try {
            GazetteerLoader::read($tmp);
        } catch (InvalidDefinition $e) {
            @unlink($tmp);

            return $e->violations !== [] ? array_values($e->violations) : [$e->getMessage()];
        }
        $this->built = null;
        if (!@rename($tmp, $this->file($locale))) {
            @unlink($tmp);

            return ['The file could not be replaced.'];
        }

        return [];
    }
}
