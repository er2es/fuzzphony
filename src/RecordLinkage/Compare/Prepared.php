<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

use Fuzzphony\RecordLinkage\Parse\PersonName;

/** @internal One reading order of a person name with what PersonNameComparator's levels read, computed once per value. */
final readonly class Prepared
{
    /**
     * @param list<string>      $sorted     the tokens sorted
     * @param list<string>      $bag        sorted, nickname-canonical, unique
     * @param list<string>      $canonGiven the given names, nickname-canonical
     * @param list<string>|null $birthBag   the birth name's bag; null without one
     */
    public function __construct(
        public PersonName $name,
        public array $sorted,
        public array $bag,
        public string $bagText,
        public array $canonGiven,
        public ?array $birthBag,
    ) {}
}
