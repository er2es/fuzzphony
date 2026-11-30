<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Integration\RecordLinkage;

use Fuzzphony\Core\Support\Coerce;

/** A decoded JSON document read by path (the tests' typed view of the command's report). */
final readonly class ReportDoc
{
    public function __construct(private mixed $data) {}

    public static function decode(string $json): self
    {
        $data = json_decode($json, true);

        return new self(is_array($data) ? $data : []);
    }

    public function at(string|int ...$path): self
    {
        $data = $this->data;
        foreach ($path as $step) {
            $data = is_array($data) && array_key_exists($step, $data) ? $data[$step] : null;
        }

        return new self($data);
    }

    public function raw(string|int ...$path): mixed
    {
        return $this->at(...$path)->data;
    }

    public function int(string|int ...$path): int
    {
        return Coerce::int($this->raw(...$path));
    }

    public function float(string|int ...$path): float
    {
        return Coerce::float($this->raw(...$path));
    }

    public function isNull(string|int ...$path): bool
    {
        return $this->raw(...$path) === null;
    }

    /** @return list<self> */
    public function rows(string|int ...$path): array
    {
        $data = $this->raw(...$path);

        return is_array($data) ? array_values(array_map(static fn(mixed $row): self => new self($row), $data)) : [];
    }

    /** @return list<mixed> */
    public function column(string $key, string|int ...$path): array
    {
        return array_map(static fn(self $row): mixed => $row->raw($key), $this->rows(...$path));
    }

    /** @return list<string> */
    public function keys(string|int ...$path): array
    {
        $data = $this->raw(...$path);

        return is_array($data) ? array_map(strval(...), array_keys($data)) : [];
    }
}
