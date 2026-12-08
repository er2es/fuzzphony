<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Active;

/**
 * @internal (experimental) One human decision as a training example: the comparator levels the reviewer saw (codes, comparator order), the
 * label, the weights version of the pair at that time. No keys and no values: refit and advise never see a person's data.
 */
final readonly class Label
{
    /** @param list<int> $levels */
    public function __construct(
        public int $id,
        public array $levels,
        public bool $same,
        public ?int $weightsVersion,
    ) {}
}
