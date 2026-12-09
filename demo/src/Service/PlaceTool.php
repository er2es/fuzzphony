<?php

declare(strict_types=1);

namespace App\Service;

/**
 * What the Places page asks of the library, through its public console commands (the demo uses only the public API): validate a gazetteer file
 * (`fuzzphony:linkage:places:check`) and compare place names without and with the gazetteer (`fuzzphony:linkage:places:compare`).
 */
interface PlaceTool
{
    /** @return array{ok: bool, rows: int, names: int, fingerprint: string, warnings: list<string>, problems: list<string>} */
    public function check(string $file): array;

    /**
     * @param list<array{string, string}> $pairs
     *
     * @return list<array{a: string, b: string, without: array{level: string, similarity: float}, with: array{level: string, similarity: float}, a_id: ?string, b_id: ?string, a_label: ?string, b_label: ?string}>
     */
    public function compare(array $pairs): array;
}
