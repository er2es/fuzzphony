<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

use Fuzzphony\Core\Exception\InvalidQuery;

enum FilterType: string
{
    case Bool = 'bool';
    case Int = 'int';
    case Float = 'float';
    case String = 'string';
    case Date = 'date';
    case DateTime = 'datetime';

    public static function fromPhpType(string $type): ?self
    {
        return match (ltrim(strtolower($type), '?\\')) {
            'bool' => self::Bool,
            'int' => self::Int,
            'float' => self::Float,
            'string' => self::String,
            'datetimeinterface', 'datetimeimmutable', 'datetime' => self::DateTime,
            default => null,
        };
    }

    /**
     * Converts a developer-supplied filter value into a bindable scalar.
     *
     * @throws InvalidQuery when the value does not fit the declared type
     */
    public function normalize(mixed $value, string $filter): bool|int|float|string
    {
        return match ($this) {
            self::Bool => is_bool($value) ? $value : throw self::mismatch($filter, 'bool', $value),
            self::Int => is_int($value) ? $value
                : (is_string($value) && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : throw self::mismatch($filter, 'int', $value)),
            self::Float => is_int($value) || is_float($value) ? (float) $value
                : (is_string($value) && is_numeric($value) ? (float) $value : throw self::mismatch($filter, 'float', $value)),
            self::String => is_string($value) || $value instanceof \Stringable ? self::text((string) $value, $filter) : throw self::mismatch($filter, 'string', $value),
            self::Date => self::toDate($value, 'Y-m-d', $filter) ?? throw self::mismatch($filter, 'date (DateTimeInterface or Y-m-d string)', $value),
            self::DateTime => self::toDate($value, \DateTimeInterface::ATOM, $filter) ?? throw self::mismatch($filter, 'datetime (DateTimeInterface or ISO-8601 string)', $value),
        };
    }

    /** PostgreSQL text cannot hold a NUL byte or invalid UTF-8: refuse them as a query error, not a SQL error. */
    private static function text(string $value, string $filter): string
    {
        if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new InvalidQuery(sprintf('Filter "%s" got a string that is not valid UTF-8 text (invalid bytes or a NUL byte).', $filter));
        }

        return $value;
    }

    private static function toDate(mixed $value, string $format, string $filter): ?string
    {
        if (is_string($value) && $value !== '') {
            try {
                $value = new \DateTimeImmutable($value);
            } catch (\Exception) {
                return null;
            }
        }
        if (!$value instanceof \DateTimeInterface) {
            return null;
        }
        // PostgreSQL would take 0000-01-01 or a BC year, but the ISO-8601 text of such a date is not portable: year 1 to 9999 only
        $year = (int) $value->format('Y');
        if ($year < 1 || $year > 9999) {
            throw new InvalidQuery(sprintf('Filter "%s" expects a date in the year 1 to 9999, got year %d.', $filter, $year));
        }

        return $value->format($format);
    }

    private static function mismatch(string $filter, string $expected, mixed $value): InvalidQuery
    {
        return new InvalidQuery(sprintf('Filter "%s" expects a %s value, got %s.', $filter, $expected, get_debug_type($value)));
    }
}
