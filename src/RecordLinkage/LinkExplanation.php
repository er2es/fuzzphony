<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage;

/**
 * @experimental Public, but without a BC promise until declared stable. The blocking statement of one probe, for a support tool or a demo: the SQL
 * with its named parameters (the parameters hold the probe's values, so do not log or show them to a viewer who may not see the probe),
 * the passes it unions, its own time (a warm second run, ms) and the planner's EXPLAIN lines. Linker::explain() makes it.
 */
final readonly class LinkExplanation
{
    /**
     * @param array<string, scalar|null> $params
     * @param list<string>               $passes
     * @param list<string>               $plan   EXPLAIN (or EXPLAIN ANALYZE, BUFFERS) output lines
     *
     * @internal Built by the engine, not by application code.
     */
    public function __construct(
        public string $sql,
        public array $params,
        public array $passes,
        public float $statementMs,
        public array $plan,
    ) {}
}
