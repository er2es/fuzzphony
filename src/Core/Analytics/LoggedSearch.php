<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Analytics;

/**
 * One search read back from the search log (SearchAnalytics::recentSearches()): who searched what, where and how it
 * went. The text is the stored one, already redacted and cut. This is personal data: see SECURITY.md.
 */
final readonly class LoggedSearch
{
    /** @internal Built by the engine, not by application code (its parameters may change in a minor release). */
    public function __construct(
        public \DateTimeImmutable $at,
        public string $index,
        /** The stored text: a tenant recorded as an int (SearchRecord accepts int or string) comes back as its decimal string. */
        public ?string $tenant,
        public ?string $user,
        public ?string $ip,
        public string $query,
        public int $hits,
        public float $tookMs,
        public bool $usedFuzzy,
        public RecordStatus $status,
        /** Whether the zero-result rescue answered the search: `hits` counts the corrected search's hits, `query` is what the visitor typed. */
        public bool $rescued = false,
    ) {}
}
