<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Incremental;

/** @internal (experimental) What one incremental cycle of a profile and tenant did: events by outcome, failures by class, a parked tenant, a busy lock. Counts only, never a key or a value. */
final class CycleResult
{
    /** @var array<string, int> */
    public array $counts = [];
    public int $failures = 0;
    /** @var array<string, int> */
    public array $failureClasses = [];
    public ?string $parked = null;
    public int $backlog = 0;
    public bool $busy = false;

    /** @param array<string, int> $counts */
    public function add(array $counts): void
    {
        foreach ($counts as $outcome => $n) {
            $this->counts[$outcome] = ($this->counts[$outcome] ?? 0) + $n;
        }
    }

    public function failed(\Throwable $e): void
    {
        ++$this->failures;
        $class = \Fuzzphony\Core\Support\ErrorSummary::describe($e);
        $this->failureClasses[$class] = ($this->failureClasses[$class] ?? 0) + 1;
    }

    public function parked(string $why, int $backlog = 0): self
    {
        $this->parked = $why;
        $this->backlog = $backlog;

        return $this;
    }

    public function busy(): self
    {
        $this->busy = true;

        return $this;
    }

    /** Events that changed something (new, updated, re-checked, deleted). */
    public function changed(): int
    {
        return array_sum(array_intersect_key($this->counts, array_flip(['new', 'update', 'recheck', 'delete'])));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['events' => $this->counts, 'failures' => $this->failures, 'failure_classes' => $this->failureClasses, 'parked' => $this->parked, 'backlog' => $this->backlog, 'busy' => $this->busy];
    }
}
