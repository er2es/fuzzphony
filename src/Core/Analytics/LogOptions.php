<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Analytics;

/**
 * The flags of Fuzzphony::logSearch() in one named object (instead of three booleans in a row): how the search was answered and as whom.
 * Passed as the last argument; when given, it replaces the `$usedFuzzy`, `$rescued`, `$system` and `$forTenant` parameters.
 */
final readonly class LogOptions
{
    /**
     * @param bool  $usedFuzzy the search needed the fuzzy (typo-tolerant) step
     * @param bool  $rescued   the search was answered by the zero-result rescue (SearchResult::$correctedFrom)
     * @param bool  $system    as SearchBuilder::asSystem()
     * @param mixed $forTenant as SearchBuilder::forTenant()
     */
    public function __construct(
        public bool $usedFuzzy = false,
        public bool $rescued = false,
        public bool $system = false,
        public mixed $forTenant = null,
    ) {}
}
