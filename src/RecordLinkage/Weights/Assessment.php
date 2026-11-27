<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

/**
 * @internal (experimental) What Freshness found: the active versions, the tenant keys with rows but no weights, and the problems by tenant
 * key (the key is '' on an index without tenant scoping).
 */
final readonly class Assessment
{
    /**
     * @param list<array{tenant: string, version: int, active: bool, trained_at: string, index_name: string, rows_at_train: int, seed: int, weights: Weights, stats: array<array-key, mixed>}> $active
     * @param list<string>                                                                                                                                                                       $untrained
     * @param array<string, string>                                                                                                                                                              $stale     the profile changed since the training: lookups are refused
     * @param array<string, string>                                                                                                                                                              $drift
     * @param array<string, string>                                                                                                                                                              $unhealthy
     */
    public function __construct(
        public array $active,
        public array $untrained,
        public array $stale,
        public array $drift,
        public array $unhealthy,
    ) {}

    /** Why a new training is due for this tenant key (a changed profile, rows without weights, or drift), else null. */
    public function reason(string $tenantKey): ?string
    {
        if (isset($this->stale[$tenantKey])) {
            return 'the profile changed since the training: ' . $this->stale[$tenantKey];
        }
        if (in_array($tenantKey, $this->untrained, true)) {
            return 'no trained weights yet';
        }
        if (isset($this->drift[$tenantKey])) {
            return 'the row count drifted: ' . $this->drift[$tenantKey];
        }

        return null;
    }

    /** @return list<string> the tenant keys a training is due for */
    public function due(): array
    {
        return array_values(array_unique([...array_keys($this->stale), ...$this->untrained, ...array_keys($this->drift)]));
    }
}
