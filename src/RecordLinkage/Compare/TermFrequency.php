<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Compare;

/**
 * @internal A comparator whose exact agreements are weaker on common values (agreeing on `Nagy` says less than on `Bodrogközy`). The
 * training counts the terms of a sample of stored values; a Comparison of such a comparator names the agreed term.
 */
interface TermFrequency
{
    /** @return list<string> the frequency terms of one stored value (prefixed by kind, e.g. `n:istvan nagy`, `f:nagy`), distinct */
    public function terms(string $value): array;
}
