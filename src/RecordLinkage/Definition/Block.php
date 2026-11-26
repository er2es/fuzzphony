<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

/** @internal (experimental) One blocking pass: candidates are retrieved by the compared field `$key` (a date also by its day/month swap when `$swapped`), optionally AND a similar `$with` field. */
final readonly class Block
{
    public function __construct(
        public string $key,
        public bool $swapped = false,
        public ?string $with = null,
    ) {}
}
