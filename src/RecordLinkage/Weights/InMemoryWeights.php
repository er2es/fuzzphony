<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

/** @internal (experimental) Weights held in memory (tests, and an application that loads them itself); PostgresWeights reads the trained versions. */
final class InMemoryWeights implements WeightsProvider
{
    /** @var array<string, Weights> */
    private array $weights = [];

    public function set(string $profile, int|string|null $tenant, Weights $weights): self
    {
        $this->weights[$profile . "\0" . Weights::tenantKey($tenant)] = $weights;

        return $this;
    }

    #[\Override]
    public function active(string $profile, int|string|null $tenant): ?Weights
    {
        return $this->weights[$profile . "\0" . Weights::tenantKey($tenant)] ?? null;
    }
}
