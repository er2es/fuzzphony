<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Golden;

/**
 * @experimental Public, but without a BC promise until declared stable. Defuses a value for a CSV a person opens in a spreadsheet: a text that starts with
 * `=`, `+`, `-`, `@`, a tab or a carriage return would run as a formula (CSV injection), so it gets a leading apostrophe. The one function every
 * golden export (the console command, the demo download) writes its cells with.
 */
final class CsvCell
{
    private const string TRIGGERS = "=+-@\t\r";

    public static function defuse(string $value): string
    {
        return $value !== '' && str_contains(self::TRIGGERS, $value[0]) ? "'" . $value : $value;
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return list<int|float|string> strings defused, numbers and null (empty) as they are
     */
    public static function row(array $row): array
    {
        return array_values(array_map(static fn(mixed $v): int|float|string => is_int($v) || is_float($v) ? $v : self::defuse(is_scalar($v) ? (string) $v : ''), $row));
    }
}
