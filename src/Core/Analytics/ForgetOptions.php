<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Analytics;

/**
 * The switches of SearchAnalytics::forget() as a named object. Passed as the last argument; when given, it replaces the `$dryRun` parameter.
 */
final readonly class ForgetOptions
{
    /** @param bool $dryRun delete nothing, only count what would be deleted */
    public function __construct(public bool $dryRun = false) {}
}
