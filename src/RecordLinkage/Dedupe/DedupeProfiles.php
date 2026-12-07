<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;

/**
 * @internal (experimental) The names of the profiles with `dedupe:`, read when iterated (the grants of fuzzphony:schema --dump-grants and
 * the doctor's privilege check list their tables; the registry also holds the #[AsLinkProfile] classes found at runtime).
 *
 * @implements \IteratorAggregate<int, string>
 */
final readonly class DedupeProfiles implements \IteratorAggregate
{
    /**
     * @param bool $incremental only the profiles that opted in to incremental linkage
     * @param bool $golden      only the profiles that opted in to a golden record
     */
    public function __construct(private ProfileRegistry $profiles, private bool $incremental = false, private bool $golden = false) {}

    public function getIterator(): \Generator
    {
        foreach ($this->profiles->all() as $profile) {
            if ($this->golden ? $profile->dedupe?->golden !== null : ($this->incremental ? $profile->dedupe?->incremental !== null : $profile->dedupe !== null)) {
                yield $profile->name;
            }
        }
    }
}
