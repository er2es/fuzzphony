<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Sql;

/** @internal Collects bound parameters; each placeholder is unique (native prepares cannot reuse names). */
final class ParameterBag
{
    /** @var array<string, scalar|null> */
    private array $params = [];

    /** @param string $prefix the placeholder names are this and a running number: bags with different prefixes can share one statement */
    public function __construct(private readonly string $prefix = 'p') {}

    public function add(bool|int|float|string|null $value): string
    {
        $name = $this->prefix . count($this->params);
        $this->params[$name] = $value;

        return ':' . $name;
    }

    /** @return array<string, scalar|null> */
    public function all(): array
    {
        return $this->params;
    }
}
