<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Definition;

use Fuzzphony\Core\Exception\InvalidArgument;

/**
 * @internal The identity of a document made of several columns (`id: [order_id, line_no]`) and its one canonical text key.
 *
 * The parts are joined with `|`; inside a part only `%` (as `%25`) and `|` (as `%7C`) are escaped, so no raw delimiter survives
 * and, for a fixed number of parts, two different tuples never share a key: `(10, 2)` is `10|2`, `('ACME', 'a|b')` is
 * `ACME|a%7Cb`. An int part is its decimal text (`x::bigint::text`), a uuid part its lowercase canonical text (`x::uuid::text`),
 * a string part the escaped text (`replace(replace(x, '%', '%25'), '|', '%7C')`): PostgreSQL and PHP produce the same bytes.
 * A key always contains `|`, so it never equals a reserved rebuild key (`*`, `*:<kind>`).
 */
final readonly class CompositeKey
{
    public const string DELIMITER = '|';

    /** The most parts a key may have. */
    public const int MAX_PARTS = 8;

    /** The longest encoded key accepted from a caller (a btree entry holds about 2.7 KB, so a real key stays far below this). */
    public const int MAX_BYTES = 8192;

    private const array ESCAPE = ['%' => '%25', '|' => '%7C'];
    private const array UNESCAPE = ['%25' => '%', '%7C' => '|'];
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @param array<string, IdType> $parts part (column) name => type, in key order */
    public function __construct(public array $parts) {}

    /**
     * The key of a definition: the columns in key order with their types (one type for every part, or one per part).
     *
     * @param list<string>                     $columns
     * @param IdType|array<string, IdType>     $types
     */
    public static function of(array $columns, IdType|array $types): self
    {
        $parts = [];
        foreach ($columns as $column) {
            $parts[$column] = $types instanceof IdType ? $types : ($types[$column] ?? IdType::Int);
        }

        return new self($parts);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->parts);
    }

    public function arity(): int
    {
        return count($this->parts);
    }

    /** @param list<string> $parts parts already in their canonical text */
    public static function encode(array $parts): string
    {
        return implode(self::DELIMITER, array_map(self::encodePart(...), $parts));
    }

    public static function encodePart(string $part): string
    {
        return strtr($part, self::ESCAPE);
    }

    /** @return list<string> */
    public static function decode(string $key): array
    {
        return array_map(self::decodePart(...), explode(self::DELIMITER, $key));
    }

    public static function decodePart(string $part): string
    {
        return strtr($part, self::UNESCAPE);
    }

    /**
     * The canonical key of an encoded key or of an associative array of every part (names exactly as declared). A wrong number of
     * parts, a missing, unknown or NULL part, a value that is not of its part's type or a non-canonical encoding is refused; the
     * message names the part, never its value.
     *
     * @param string|array<array-key, mixed> $key
     *
     * @throws InvalidArgument
     */
    public function canonical(string|array $key): string
    {
        return self::encode(array_map(static fn(int|string $v): string => (string) $v, array_values($this->parts($key))));
    }

    /**
     * The typed parts of a key (int parts as int): see canonical().
     *
     * @param string|array<array-key, mixed> $key
     *
     * @return array<string, int|string>
     *
     * @throws InvalidArgument
     */
    public function parts(string|array $key): array
    {
        $raw = is_string($key) ? $this->fromString($key) : $this->fromArray($key);
        $typed = [];
        foreach ($this->parts as $name => $type) {
            $typed[$name] = self::typed($name, $type, $raw[$name]);
        }
        // the same limit for both forms: the length of the canonical encoded key (a key string is checked up front, too, before it is split)
        if (strlen(self::encode(array_map(static fn(int|string $v): string => (string) $v, array_values($typed)))) > self::MAX_BYTES) {
            throw self::refused(sprintf('the key is longer than %d bytes', self::MAX_BYTES));
        }

        return $typed;
    }

    /** @return array<string, string> */
    private function fromString(string $key): array
    {
        if (strlen($key) > self::MAX_BYTES) {
            throw self::refused(sprintf('the key is longer than %d bytes', self::MAX_BYTES));
        }
        $encoded = explode(self::DELIMITER, $key);
        if (count($encoded) !== $this->arity()) {
            throw self::refused(sprintf('wrong number of parts (expected %d)', $this->arity()));
        }
        $raw = [];
        foreach ($this->names() as $i => $name) {
            $part = self::decodePart($encoded[$i]);
            if (self::encodePart($part) !== $encoded[$i]) {
                throw self::refused(sprintf('part %s is not canonically encoded (only "%%" as %%25 and "|" as %%7C are escaped)', $name));
            }
            $raw[$name] = $part;
        }

        return $raw;
    }

    /**
     * @param array<array-key, mixed> $key
     *
     * @return array<string, int|string>
     */
    private function fromArray(array $key): array
    {
        foreach (array_keys($key) as $name) {
            if (!isset($this->parts[$name])) {
                throw self::refused(sprintf('unknown part "%s" (parts: %s)', $name, implode(', ', $this->names())));
            }
        }
        $raw = [];
        foreach ($this->names() as $name) {
            if (!array_key_exists($name, $key)) {
                throw self::refused(sprintf('part %s is missing', $name));
            }
            $value = $key[$name];
            if ($value === null) {
                throw self::refused(sprintf('part %s is NULL', $name));
            }
            if (!is_int($value) && !is_string($value)) {
                throw self::refused(sprintf('part %s is not %s', $name, self::what($this->parts[$name])));
            }
            if (is_string($value) && strlen($value) > self::MAX_BYTES) {
                // longer than any key may be whatever the other parts are: refused before it is validated (parts() checks the whole key)
                throw self::refused(sprintf('the key is longer than %d bytes', self::MAX_BYTES));
            }
            $raw[$name] = $value;
        }

        return $raw;
    }

    private static function typed(string $name, IdType $type, int|string $value): int|string
    {
        if (is_int($value)) {
            return $type === IdType::Int ? $value : self::typed($name, $type, (string) $value);
        }
        $typed = match ($type) {
            IdType::Int => self::int($value),
            IdType::Uuid => preg_match(self::UUID, $value) === 1 ? strtolower($value) : null,
            IdType::String => preg_match('//u', $value) === 1 && !str_contains($value, "\0") ? $value : null,
        };
        if ($typed === null) {
            throw self::refused(sprintf('part %s is not %s', $name, self::what($type)));
        }
        return $typed;
    }

    /** The integer of a canonical decimal text in the bigint range ("7", "-7"; not "007", "+7", " 7", "-0"). */
    private static function int(string $value): ?int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($int) && (string) $int === $value ? $int : null;
    }

    private static function what(IdType $type): string
    {
        return match ($type) {
            IdType::Int => 'an integer',
            IdType::Uuid => 'a UUID',
            IdType::String => 'a string (valid UTF-8 without NUL bytes)',
        };
    }

    private static function refused(string $why): InvalidArgument
    {
        return new InvalidArgument('Composite key refused: ' . $why . '.');
    }
}
