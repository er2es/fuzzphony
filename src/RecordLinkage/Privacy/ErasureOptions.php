<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Privacy;

/**
 * @experimental Public, but without a BC promise until declared stable. The switches of LinkQuery::forget() as a named object.
 */
final readonly class ErasureOptions
{
    /** @param bool $dryRun report the counts and change nothing */
    public function __construct(public bool $dryRun = false) {}
}
