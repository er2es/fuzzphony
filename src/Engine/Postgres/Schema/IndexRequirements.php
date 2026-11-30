<?php

declare(strict_types=1);

namespace Fuzzphony\Engine\Postgres\Schema;

use Fuzzphony\Core\Definition\IndexDefinition;

/**
 * @internal (experimental) Secondary indexes of a sidecar that another part of the library asks for (record linkage's per-field
 * trigram GIN, see LinkageIndexes). The schema generator adds them to indexes(), so `schema --apply` builds them, the shadow
 * rebuild copies them and the doctor checks them like its own. An engine built without requirements has none of this: no extra
 * index, no extra statement.
 */
interface IndexRequirements
{
    /** The end of every suffix indexes() returns (a PostgreSQL regex too): the apply drops, the doctor reports one no profile needs. */
    public const string NAME_TAIL = 'link_fz_[0-9a-f]{8}';
    /**
     * The statistics target of a required index's expression. The planner estimates a `<%` condition on it by running word_similarity()
     * over the expression's most common values and histogram: at the default 100 entries about 1 ms of planning per condition, more
     * than the lookup itself; 10 entries keep an estimate at a tenth of the cost (measured: name pass planning 1.0 -> 0.14 ms).
     */
    public const int STATISTICS = 10;

    /**
     * @return array<string, string> index name suffix (matching NAME_TAIL, the hash of the definition) => "USING ..." (DDL, no alias)
     */
    public function indexes(IndexDefinition $index, Names $names): array;
}
