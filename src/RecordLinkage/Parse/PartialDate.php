<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Parse;

/** @internal A date with optional month and day (a year-only or year-month probe is allowed). */
final readonly class PartialDate
{
    public function __construct(
        public int $year,
        public ?int $month = null,
        public ?int $day = null,
    ) {
    }

    public function isFull(): bool
    {
        return $this->month !== null && $this->day !== null;
    }
}
