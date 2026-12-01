<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Scoring;

use Fuzzphony\RecordLinkage\Compare\Comparator as Working;

/** @internal The smallint code of a comparison level as stored with a pair (the index of the level name in its comparator) and back. */
final readonly class LevelCodec
{
    /** @param array<string, array<string, int>> $index field => level name => code */
    private function __construct(private array $index) {}

    /** @param array<string, Working> $comparators */
    public static function of(array $comparators): self
    {
        return new self(array_map(static fn(Working $c): array => array_flip($c->levels()), $comparators));
    }

    public function encode(string $field, string $level): int
    {
        return $this->index[$field][$level];
    }

    /** @return list<int> the codes of a stored `{1,2,3}` literal */
    public static function decode(string $literal): array
    {
        $inner = trim($literal, '{}');

        return $inner === '' ? [] : array_map(intval(...), explode(',', $inner));
    }

    /** @param list<int> $codes */
    public static function literal(array $codes): string
    {
        return '{' . implode(',', $codes) . '}';
    }
}
