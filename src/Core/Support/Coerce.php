<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Support;

/**
 * @internal Narrows a mixed value (a PDO row column, a Console argument, ...) to the
 * scalar type the caller already knows it holds, without an unchecked cast.
 */
final class Coerce
{
    public static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** Decodes JSON text; null for text that is not valid JSON (the caller treats that as "no document"). */
    public static function json(string $text): mixed
    {
        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    public static function float(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
}
