<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Store;

use Fuzzphony\Core\Support\Coerce;

/**
 * @internal How a compared value is read from a sidecar row. Two modes that are never merged: `raw` (a lookup and an evaluation keep the
 * stored text as it is) and `trimmed` (a dedupe run and the trainer trim it and read an empty text as missing).
 */
final class RowValues
{
    public static function raw(mixed $value): ?string
    {
        return $value === null ? null : Coerce::str($value);
    }

    public static function trimmed(mixed $value): ?string
    {
        $text = $value === null ? null : trim(Coerce::str($value));

        return $text === '' ? null : $text;
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $columns field => column
     *
     * @return array<string, ?string> field => trimmed value
     */
    public static function trimmedColumns(array $row, string $prefix, array $columns): array
    {
        return array_map(static fn(string $c): ?string => self::trimmed($row[$prefix . $c] ?? null), $columns);
    }
}
