<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Observability;

use Fuzzphony\Core\Observability\MetricsCollector;
use Prometheus\CollectorRegistry;

/** @internal Translates Fuzzphony's metric calls into promphp's CollectorRegistry API. */
final readonly class PrometheusMetricsCollector implements MetricsCollector
{
    public function __construct(private CollectorRegistry $registry) {}

    #[\Override]
    public function increment(string $event, array $labels = [], int $by = 1): void
    {
        $this->registry->getOrRegisterCounter('', self::name($event), $event, array_keys($labels))
            ->incBy($by, self::labelValues($labels));
    }

    /** In milliseconds: what is observed ends in `_ms`, and the default buckets of the library are seconds. */
    private const array MILLISECONDS = [1, 2.5, 5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10_000, 30_000, 60_000];

    #[\Override]
    public function observe(string $event, float $value, array $labels = []): void
    {
        $this->registry->getOrRegisterHistogram('', self::name($event), $event, array_keys($labels), str_ends_with($event, '_ms') ? self::MILLISECONDS : null)
            ->observe($value, self::labelValues($labels));
    }

    #[\Override]
    public function gauge(string $event, float $value, array $labels = []): void
    {
        $this->registry->getOrRegisterGauge('', self::name($event), $event, array_keys($labels))
            ->set($value, self::labelValues($labels));
    }

    /** Prometheus metric names must match [a-zA-Z_:][a-zA-Z0-9_:]* — guard()'s own operation names
     * (e.g. "queue processing", "source ids") contain spaces, so more than the dot needs folding. */
    private static function name(string $event): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9_:]+/', '_', $event);
    }

    /**
     * @param array<string, scalar> $labels
     *
     * @return list<string>
     */
    private static function labelValues(array $labels): array
    {
        return array_map(static fn(bool|float|int|string $v): string => (string) $v, array_values($labels));
    }
}
