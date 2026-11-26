<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Weights;

/** @internal (experimental) Weights held in memory (tests, and an application that loads them itself); the stored versions come with the training. */
final class InMemoryWeights implements WeightsProvider
{
    /** @var array<string, Weights> */
    private array $weights = [];

    public function set(string $profile, int|string|null $tenant, Weights $weights): self
    {
        $this->weights[self::key($profile, $tenant)] = $weights;

        return $this;
    }

    public function active(string $profile, int|string|null $tenant): ?Weights
    {
        return $this->weights[self::key($profile, $tenant)] ?? null;
    }

    private static function key(string $profile, int|string|null $tenant): string
    {
        // the type is part of the key: tenant 7 and tenant "7" of a string tenant filter arrive normalised the same way by the lookup
        return $profile . "\0" . ($tenant === null ? '' : get_debug_type($tenant) . ':' . $tenant);
    }
}
