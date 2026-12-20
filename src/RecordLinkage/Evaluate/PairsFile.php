<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Evaluate;

use Fuzzphony\Core\Exception\InvalidQuery;

/**
 * @internal (experimental) The labelled pairs of the operator, streamed line by line: a header with key_a, key_b, label (and optionally
 * tenant), then one pair per line. A malformed line is counted and remembered by its LINE NUMBER only (a value is never echoed); a file
 * over the size or row limit is refused.
 */
final class PairsFile
{
    public const int MAX_BYTES = 256 * 1024 * 1024;
    public const int MAX_ROWS = 2_000_000;
    public const int MAX_KEY_BYTES = 1000;
    /** The malformed line numbers kept for the report (the count is exact). */
    public const int KEEP_LINES = 20;

    private const array SAME = ['same' => true, '1' => true, 'true' => true];
    private const array DIFFERENT = ['different' => false, '0' => false, 'false' => false];

    private int $malformed = 0;
    /** @var list<int> */
    private array $lines = [];
    private int $rows = 0;

    public function malformed(): int
    {
        return $this->malformed;
    }

    /** @return list<int> the first malformed line numbers */
    public function malformedLines(): array
    {
        return $this->lines;
    }

    /** Counts a line the caller found unusable (a key that is no key of the index). */
    public function reject(int $line): void
    {
        ++$this->malformed;
        if (count($this->lines) < self::KEEP_LINES) {
            $this->lines[] = $line;
        }
    }

    /**
     * @return \Generator<int, array{line: int, a: string, b: string, same: bool, tenant: string|null}>
     *
     * @throws InvalidQuery an unreadable or oversized file, a missing header, more than MAX_ROWS lines
     */
    public function read(string $path): \Generator
    {
        $size = is_file($path) && is_readable($path) ? filesize($path) : false;
        if ($size === false) {
            throw new InvalidQuery('The pairs file cannot be read.');
        }
        if ($size > self::MAX_BYTES) {
            throw new InvalidQuery(sprintf('The pairs file is larger than %d MiB: split it.', self::MAX_BYTES / 1048576));
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            // the file vanished between the readability check above and the open
            throw new InvalidQuery('The pairs file cannot be read.'); // @codeCoverageIgnore
        }
        try {
            $header = fgets($handle);
            $columns = $header === false ? null : self::columns($header);
            if ($columns === null) {
                throw new InvalidQuery('The pairs file needs a header line with the columns key_a, key_b, label (and optionally tenant).');
            }
            $line = 1;
            while (($text = fgets($handle, 65536)) !== false) {
                ++$line;
                if (!str_ends_with($text, "\n") && !feof($handle)) { // a line longer than the buffer is never a pair
                    while (($rest = fgets($handle, 65536)) !== false && !str_ends_with($rest, "\n")) {
                    }
                    $this->reject($line);
                    continue;
                }
                $text = rtrim($text, "\r\n");
                if (trim($text) === '') {
                    continue;
                }
                if (++$this->rows > self::MAX_ROWS) {
                    throw new InvalidQuery(sprintf('The pairs file has more than %d pairs: split it.', self::MAX_ROWS));
                }
                $pair = self::pair($text, $columns, $line);
                if ($pair === null) {
                    $this->reject($line);
                    continue;
                }
                yield $pair;
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return array{a: int, b: int, label: int, tenant: int|null}|null the column positions by name */
    private static function columns(string $header): ?array
    {
        $header = preg_replace('/^\xEF\xBB\xBF/', '', rtrim($header, "\r\n")) ?? '';
        $names = array_map(static fn(?string $n): string => strtolower(trim((string) $n)), str_getcsv($header, ',', '"', ''));
        $at = static fn(string $name): int|false => array_search($name, $names, true);
        $a = $at('key_a');
        $b = $at('key_b');
        $label = $at('label');
        if ($a === false || $b === false || $label === false) {
            return null;
        }
        $tenant = $at('tenant');

        return ['a' => $a, 'b' => $b, 'label' => $label, 'tenant' => $tenant === false ? null : $tenant];
    }

    /**
     * @param array{a: int, b: int, label: int, tenant: int|null} $columns
     *
     * @return array{line: int, a: string, b: string, same: bool, tenant: string|null}|null
     */
    private static function pair(string $text, array $columns, int $line): ?array
    {
        $cells = str_getcsv($text, ',', '"', '');
        $a = trim($cells[$columns['a']] ?? '');
        $b = trim($cells[$columns['b']] ?? '');
        $label = strtolower(trim($cells[$columns['label']] ?? ''));
        $same = self::SAME[$label] ?? self::DIFFERENT[$label] ?? null;
        if ($a === '' || $b === '' || $same === null || strlen($a) > self::MAX_KEY_BYTES || strlen($b) > self::MAX_KEY_BYTES) {
            return null;
        }
        $tenant = $columns['tenant'] === null ? '' : trim($cells[$columns['tenant']] ?? '');

        return ['line' => $line, 'a' => $a, 'b' => $b, 'same' => $same, 'tenant' => $tenant === '' ? null : $tenant];
    }
}
