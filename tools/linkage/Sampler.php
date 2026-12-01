<?php

declare(strict_types=1);

namespace Fuzzphony\Tools\Linkage;

/**
 * Polls named probes at a fixed interval while a long step runs and keeps the maximum of each (container RSS, child process memory,
 * run-table sizes). The clock is injected so the cadence is testable; a probe that throws or returns null is skipped, never fatal.
 */
final class Sampler
{
    /** @var array<string, float> */
    private array $max = [];

    private int $ticks = 0;

    private ?float $last = null;

    /**
     * @param array<string, callable(): (float|int|null)> $probes
     * @param \Closure(): float                           $clock
     */
    public function __construct(private readonly array $probes, private readonly float $interval, private readonly \Closure $clock) {}

    /** Takes a sample when the interval has passed since the last one (the first call always samples). Returns whether it did. */
    public function tick(): bool
    {
        $now = ($this->clock)();
        if ($this->last !== null && $now - $this->last < $this->interval) {
            return false;
        }
        $this->last = $now;
        ++$this->ticks;
        foreach ($this->probes as $name => $probe) {
            try {
                $value = $probe();
            } catch (\Throwable) {
                continue;
            }
            if ($value !== null) {
                $this->max[$name] = max($this->max[$name] ?? (float) $value, (float) $value);
            }
        }

        return true;
    }

    /** @return array<string, float> */
    public function max(): array
    {
        return $this->max;
    }

    public function ticks(): int
    {
        return $this->ticks;
    }
}
