<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Exception\InvalidQuery;

/**
 * @internal (experimental) The options of a dedupe run: rows per key batch and pairs per scoring batch (each batch commits with the
 * cursor), continue (`resume`) or discard (`restart`) an unfinished run, and `dryRun` (everything but the swap: the live clusters stay).
 */
final readonly class DedupeOptions
{
    public function __construct(
        public int $batch = 20000,
        public bool $resume = false,
        public bool $restart = false,
        public bool $dryRun = false,
    ) {
        if ($batch < 1) {
            throw new InvalidQuery('dedupe: the batch size must be at least 1.');
        }
        if ($resume && $restart) {
            throw new InvalidQuery('dedupe: --resume and --restart exclude each other.');
        }
    }
}
