<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Maintenance;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;

/** @internal (experimental) When the worker may retrain: how often it looks, how many automatic trainings per profile and tenant a day, and an optional daily window (server local time). */
final readonly class RetrainSchedule
{
    /** @var array{int, int}|null the window as minutes of the day, [from, to); to < from wraps over midnight */
    private ?array $window;

    /**
     * @param int         $interval  seconds between two looks at the weights (a look reads the row counts)
     * @param int         $maxPerDay automatic trainings per profile and tenant in 24 hours (the versions kept are WeightsStore::KEEP)
     * @param string|null $window    "HH:MM-HH:MM", e.g. "02:00-05:00"; null = any time
     */
    public function __construct(
        public int $interval = 3_600,
        public int $maxPerDay = 1,
        ?string $window = null,
        /** The configuration key the messages name (the purge job reuses the schedule). */
        string $config = 'fuzzphony.linkage.retrain',
    ) {
        if ($interval < 1) {
            throw new InvalidConfiguration(sprintf('%s.interval must be at least 1 second, got %d.', $config, $interval));
        }
        if ($maxPerDay < 1 || $maxPerDay > WeightsStore::KEEP) {
            throw new InvalidConfiguration(sprintf('%s.max_per_day must be between 1 and %d, got %d.', $config, WeightsStore::KEEP, $maxPerDay));
        }
        $this->window = $window === null ? null : self::parse($window, $config);
    }

    /** Whether the time of day of this timestamp (server local time) is in the window. */
    public function open(float $now): bool
    {
        if ($this->window === null) {
            return true;
        }
        $minute = (int) date('G', (int) $now) * 60 + (int) date('i', (int) $now);
        [$from, $to] = $this->window;

        return $from < $to ? ($minute >= $from && $minute < $to) : ($minute >= $from || $minute < $to);
    }

    /** @return array{int, int} */
    private static function parse(string $window, string $config): array
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/', $window, $m) !== 1) {
            throw new InvalidConfiguration(sprintf('%s.window must look like "02:00-05:00" (HH:MM-HH:MM, server time), got "%s".', $config, $window));
        }
        $from = (int) $m[1] * 60 + (int) $m[2];
        $to = (int) $m[3] * 60 + (int) $m[4];
        if ($from === $to) {
            throw new InvalidConfiguration(sprintf('%s.window "%s" is empty; leave it out to allow any time.', $config, $window));
        }

        return [$from, $to];
    }
}
