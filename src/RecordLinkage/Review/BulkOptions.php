<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Review;

/**
 * @experimental Public, but without a BC promise until declared stable. The switches of LinkQuery::decideWhere() as a named object.
 */
final readonly class BulkOptions
{
    /**
     * @param int  $max   the most pairs the call may cover (1..the ceiling, see LinkQuery::bulkCeiling())
     * @param bool $apply decide the pairs; false (the default) is a dry run that changes nothing
     * @param bool $undo  revert the pairs already decided as the given decision
     */
    public function __construct(
        public int $max = 1000,
        public bool $apply = false,
        public bool $undo = false,
    ) {}
}
