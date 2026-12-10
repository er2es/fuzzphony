<?php

declare(strict_types=1);

namespace Fuzzphony\Tools\Linkage;

use Fuzzphony\Core\Text\CjkTokenizer;
use Fuzzphony\Core\Text\TraditionalSimplified;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Locale\PackLoader;

final class ReviewKitPairs
{
    /**
     * @param array<string, list<array{string, string, int, string}>> $cjk script => [query, document, ideal, note]
     * @param list<array{string, string, string, string}>             $hu  [probe place, candidate place, ideal level, note]
     */
    public function __construct(public readonly array $cjk, public readonly array $hu) {}
}

/**
 * Builds the tables of the native-speaker review kits (docs/review-kits) from the real data and code: the fold table, the analyzer's tokens
 * and verdict for each curated pair, the gazetteer rows and the comparator's level for each place pair. The kits keep their prose by hand and
 * mark the generated parts `<!-- generated:name -->` ... `<!-- /generated:name -->`; `tools/linkage/review-kit-export.php --check` (and a unit
 * test) fail when a kit no longer equals what the code produces.
 */
final class ReviewKit
{
    public const array SCRIPTS = ['ja' => ['Japanese (kana and kanji)', false], 'zh' => ['Chinese (simplified and traditional)', true], 'ko' => ['Korean (hangul)', false]];

    /** @param string $root the repository root */
    public function __construct(private readonly string $root) {}

    /** @return array<string, string> kit file (relative to the root) => its content, with the generated blocks filled in */
    public function files(): array
    {
        $data = $this->pairs();
        $cjk = $this->cjkRows($data->cjk);
        $hu = $this->huRows($data->hu);
        $blocks = [
            'cjk-fold' => $this->foldBlock(),
            'cjk-summary' => $this->cjkSummary($cjk),
            'cjk-ja' => $this->cjkTable($cjk['ja']),
            'cjk-zh' => $this->cjkTable($cjk['zh']),
            'cjk-ko' => $this->cjkTable($cjk['ko']),
            'hu-gazetteer' => $this->gazetteerBlock(),
            'hu-aliases' => $this->aliasBlock(),
            'hu-summary' => $this->huSummary($hu),
            'hu-pairs' => $this->huTable($hu),
        ];
        $out = [];
        foreach (['docs/review-kits/cjk-review-kit.md', 'docs/review-kits/hu-gazetteer-review-kit.md'] as $file) {
            $out[$file] = $this->fill((string) file_get_contents($this->root . '/' . $file), $blocks, $file);
        }
        $out['docs/review-kits/cjk-pairs.csv'] = $this->csv(['id', 'script', 'query', 'document', 'ideal', 'engine', 'note', 'verdict', 'why', 'severity'], $this->cjkCsv($cjk));
        $out['docs/review-kits/hu-places-pairs.csv'] = $this->csv(['id', 'probe', 'candidate', 'ideal', 'engine', 'note', 'verdict', 'why', 'severity'], $this->huCsv($hu));

        return $out;
    }

    private function pairs(): ReviewKitPairs
    {
        $pairs = require $this->root . '/tools/linkage/review-kit-pairs.php';

        return $pairs instanceof ReviewKitPairs ? $pairs : throw new \RuntimeException('review-kit-pairs.php must return a ReviewKitPairs');
    }

    /** @param array<string, string> $blocks */
    private function fill(string $text, array $blocks, string $file): string
    {
        $text = str_replace("\r\n", "\n", $text);
        foreach ($blocks as $name => $content) {
            $pattern = '/(<!-- generated:' . preg_quote($name, '/') . ' -->\n).*?(<!-- \/generated:' . preg_quote($name, '/') . ' -->)/s';
            $count = 0;
            $text = (string) preg_replace_callback($pattern, static fn(array $m): string => $m[1] . $content . "\n" . $m[2], $text, 1, $count);
            if ($count === 0 && str_contains($text, 'generated:' . $name)) {
                throw new \RuntimeException($file . ': block ' . $name . ' is malformed');
            }
        }

        return $text;
    }

    /**
     * @param array<string, list<array{string, string, int, string}>> $pairs
     *
     * @return array<string, list<array{query: string, doc: string, ideal: int, engine: int, note: string, folded: string, tokens: string}>>
     */
    private function cjkRows(array $pairs): array
    {
        $rows = [];
        foreach ($pairs as $script => $list) {
            $zh = self::SCRIPTS[$script][1];
            foreach ($list as [$query, $doc, $ideal, $note]) {
                $rows[$script][] = [
                    'query' => $query, 'doc' => $doc, 'ideal' => $ideal, 'engine' => self::searchMatches($query, $doc, $zh) ? 1 : 0, 'note' => $note,
                    'folded' => CjkTokenizer::linkageText($doc, $zh), 'tokens' => trim((string) preg_replace('/\s+/u', ' ', CjkTokenizer::indexText($doc, $zh))),
                ];
            }
        }

        return $rows;
    }

    /**
     * What the cjk analyzer answers: the query is split at spaces into words that must all occur; the tokens of one word (bigrams, a one
     * character word is a prefix) must follow each other in the stored tokens. The PHP twin of the tokenizer, as the SQL twin is tested against it.
     */
    public static function searchMatches(string $query, string $document, bool $zh): bool
    {
        $stored = preg_split('/[^\p{L}\p{N}\p{M}]+/u', CjkTokenizer::indexText($document, $zh), -1, PREG_SPLIT_NO_EMPTY);
        $stored = $stored === false ? [] : $stored;
        $stored = array_values(array_map(mb_strtolower(...), $stored));
        $words = preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY);
        $words = $words === false ? [] : $words;
        foreach ($words as $word) {
            $tokens = CjkTokenizer::queryTokens($word, $zh);
            if ($tokens === []) {
                continue;
            }
            $found = false;
            foreach (array_keys($stored) as $start) {
                $at = $start;
                foreach ($tokens as $i => [$lexeme, $prefix, $step]) {
                    $token = $stored[$at] ?? null;
                    if ($token === null || ($prefix ? !str_starts_with($token, $lexeme) : $token !== $lexeme)) {
                        continue 2;
                    }
                    $at += $step;
                    unset($i);
                }
                $found = true;

                break;
            }
            if (!$found) {
                return false;
            }
        }

        return true;
    }

    private function foldBlock(): string
    {
        $from = mb_str_split(TraditionalSimplified::TRADITIONAL);
        $to = mb_str_split(TraditionalSimplified::SIMPLIFIED);
        $lines = ['The Chinese fold maps ' . count($from) . ' traditional Han characters to one simplified character each (generated from ICU, `tools/gen-cjk-table.php`). The first 60 entries, in code point order, and every fifth entry after that up to 200 more, as a sample; the whole table is `src/Core/Text/TraditionalSimplified.php`.', '', '| traditional | simplified | traditional | simplified | traditional | simplified | traditional | simplified |', '|---|---|---|---|---|---|---|---|'];
        $sample = [];
        foreach ($from as $i => $char) {
            if ($i < 60 || ($i % 5 === 0 && count($sample) < 260)) {
                $sample[] = [$char, $to[$i]];
            }
        }
        foreach (array_chunk($sample, 4) as $chunk) {
            $cells = [];
            foreach ($chunk as [$a, $b]) {
                $cells[] = $a . ' | ' . $b;
            }
            while (count($cells) < 4) {
                $cells[] = ' | ';
            }
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
        }
        $lines[] = '';
        $lines[] = 'Left out on purpose (valid simplified characters of their own): 俱, 著, 藉. Applied to every field with `analyzer: cjk_zh`; Japanese and Korean fields (`analyzer: cjk`) keep Han characters as written.';
        $kana = [];
        foreach ([[0x3041, 0x3096, 0x30A1], [0x309D, 0x309E, 0x30FD]] as [$a, $b, $target]) {
            $kana[] = sprintf('U+%04X-U+%04X to U+%04X-U+%04X (`%s-%s` to `%s-%s`)', $a, $b, $target, $target + $b - $a, mb_chr($a), mb_chr($b), mb_chr($target), mb_chr($target + $b - $a));
        }
        $lines[] = '';
        $lines[] = 'Kana fold (all analyzers): hiragana to katakana, ' . implode(' and ', $kana) . '. Before that, Unicode NFKC (full-width Latin and digits, half-width katakana, compatibility forms).';

        return implode("\n", $lines);
    }

    /** @param array<string, list<array{query: string, doc: string, ideal: int, engine: int, note: string, folded: string, tokens: string}>> $rows */
    private function cjkSummary(array $rows): string
    {
        $lines = ['| script | pairs | ideal match | ideal no match | engine agrees with the ideal | engine differs (listed in the table) |', '|---|---|---|---|---|---|'];
        foreach (self::SCRIPTS as $script => [$label]) {
            $list = $rows[$script];
            $yes = count(array_filter($list, static fn(array $r): bool => $r['ideal'] === 1));
            $differs = count(array_filter($list, static fn(array $r): bool => $r['ideal'] !== $r['engine']));
            $lines[] = sprintf('| %s | %d | %d | %d | %d | %d |', $label, count($list), $yes, count($list) - $yes, count($list) - $differs, $differs);
        }

        return implode("\n", $lines);
    }

    /** @param list<array{query: string, doc: string, ideal: int, engine: int, note: string, folded: string, tokens: string}> $rows */
    private function cjkTable(array $rows): string
    {
        $lines = ['| # | query | document | ideal | engine | stored tokens of the document | note |', '|---|---|---|---|---|---|---|'];
        foreach ($rows as $i => $r) {
            $lines[] = sprintf('| %d | %s | %s | %s | %s | %s | %s |', $i + 1, self::cell($r['query']), self::cell($r['doc']), $r['ideal'] === 1 ? 'match' : 'no match', $r['engine'] === 1 ? 'match' : 'no match', self::cell($r['tokens']), self::cell($r['note']));
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, list<array{query: string, doc: string, ideal: int, engine: int, note: string, folded: string, tokens: string}>> $rows
     *
     * @return list<list<string>>
     */
    private function cjkCsv(array $rows): array
    {
        $out = [];
        foreach ($rows as $script => $list) {
            foreach ($list as $i => $r) {
                $out[] = [$script . '-' . ($i + 1), $script, $r['query'], $r['doc'], $r['ideal'] === 1 ? 'match' : 'no match', $r['engine'] === 1 ? 'match' : 'no match', $r['note'], '', '', ''];
            }
        }

        return $out;
    }

    private function gazetteerBlock(): string
    {
        $handle = fopen($this->root . '/src/RecordLinkage/Resources/places/hu.sample.csv', 'rb');
        if ($handle === false) {
            throw new \RuntimeException('hu.sample.csv');
        }
        $header = fgetcsv($handle, null, ',', '"', '');
        $names = [];
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row = array_map(static fn(?string $value): string => $value ?? '', $row);
            $rows[] = $row;
            $names[$row[0]] ??= $row[1] ?? '';
        }
        fclose($handle);
        $lines = [count($rows) . ' rows (`src/RecordLinkage/Resources/places/hu.sample.csv`). `kind`: canonical (the standard name), alias (another current spelling), historical (the Hungarian name of a place now outside Hungary), district (a Budapest district). `parent` is the containing place.', '', '| id | name | kind | parent |', '|---|---|---|---|'];
        foreach ($rows as $row) {
            $parent = ($row[3] ?? '') !== '' ? ($names[$row[3]] ?? $row[3]) : '';
            $lines[] = sprintf('| %s | %s | %s | %s |', self::cell($row[0]), self::cell($row[1]), self::cell($row[2] ?? ''), self::cell($parent));
        }
        unset($header);

        return implode("\n", $lines);
    }

    private function aliasBlock(): string
    {
        $pack = PackLoader::load(['hu']);
        $lines = ['Written as the engine stores text (lower case, no accents, no punctuation).', '', '**Place abbreviations and spellings** (`places`): the written form becomes the place', '', '| written form | becomes |', '|---|---|'];
        foreach ($pack->places as $from => $to) {
            $lines[] = '| ' . self::cell($from) . ' | ' . self::cell($to) . ' |';
        }
        $lines[] = '';
        $lines[] = '**Regions** (`regions`): places of one region are `same_region`';
        $lines[] = '';
        $lines[] = '| place | region |';
        $lines[] = '|---|---|';
        foreach ($pack->regions as $place => $region) {
            $lines[] = '| ' . self::cell($place) . ' | ' . self::cell($region) . ' |';
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<array{string, string, string, string}> $pairs
     *
     * @return list<array{probe: string, candidate: string, ideal: string, engine: string, note: string}>
     */
    private function huRows(array $pairs): array
    {
        $dir = sys_get_temp_dir() . '/fz-review-kit-' . bin2hex(random_bytes(4));
        mkdir($dir);
        copy($this->root . '/src/RecordLinkage/Resources/places/hu.sample.csv', $dir . '/hu.places.csv');
        try {
            $comparator = new PlaceComparator(PackLoader::load(['hu'], [], [$dir]));
            $rows = [];
            foreach ($pairs as [$probe, $candidate, $ideal, $note]) {
                $rows[] = ['probe' => $probe, 'candidate' => $candidate, 'ideal' => $ideal, 'engine' => $comparator->compare($probe, $candidate)->level, 'note' => $note];
            }
        } finally {
            @unlink($dir . '/hu.places.csv');
            @rmdir($dir);
        }

        return $rows;
    }

    /** @param list<array{probe: string, candidate: string, ideal: string, engine: string, note: string}> $rows */
    private function huSummary(array $rows): string
    {
        $lines = ['| level | pairs | engine agrees with the ideal |', '|---|---|---|'];
        foreach (['exact', 'close', 'same_region', 'disagree'] as $level) {
            $of = array_filter($rows, static fn(array $r): bool => $r['ideal'] === $level);
            $agree = array_filter($of, static fn(array $r): bool => $r['engine'] === $r['ideal']);
            $lines[] = sprintf('| %s | %d | %d |', $level, count($of), count($agree));
        }

        return implode("\n", $lines);
    }

    /** @param list<array{probe: string, candidate: string, ideal: string, engine: string, note: string}> $rows */
    private function huTable(array $rows): string
    {
        $lines = ['| # | place A | place B | ideal | engine | note |', '|---|---|---|---|---|---|'];
        foreach ($rows as $i => $r) {
            $lines[] = sprintf('| %d | %s | %s | %s | %s | %s |', $i + 1, self::cell($r['probe']), self::cell($r['candidate']), $r['ideal'], $r['engine'], self::cell($r['note']));
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<array{probe: string, candidate: string, ideal: string, engine: string, note: string}> $rows
     *
     * @return list<list<string>>
     */
    private function huCsv(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = ['hu-' . ($i + 1), $r['probe'], $r['candidate'], $r['ideal'], $r['engine'], $r['note'], '', '', ''];
        }

        return $out;
    }

    /**
     * @param list<string>       $header
     * @param list<list<string>> $rows
     */
    private function csv(array $header, array $rows): string
    {
        $out = '';
        foreach ([$header, ...$rows] as $row) {
            $out .= implode(',', array_map(static fn(string $v): string => preg_match('/[",\n]/', $v) === 1 ? '"' . str_replace('"', '""', $v) . '"' : $v, $row)) . "\n";
        }

        return $out;
    }

    private static function cell(string $value): string
    {
        return str_replace(['|', "\n"], ['\|', ' '], $value);
    }
}
