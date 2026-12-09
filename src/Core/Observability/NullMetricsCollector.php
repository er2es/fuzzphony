<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Observability;

/** @internal The library-level default: zero cost, zero behavior, for an application that wires nothing. */
final class NullMetricsCollector implements MetricsCollector
{
    #[\Override]
    public function increment(string $event, array $labels = [], int $by = 1): void {}

    #[\Override]
    public function observe(string $event, float $value, array $labels = []): void {}

    #[\Override]
    public function gauge(string $event, float $value, array $labels = []): void {}
}
