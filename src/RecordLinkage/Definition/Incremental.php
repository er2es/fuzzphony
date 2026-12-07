<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Definition;

use Fuzzphony\Core\Exception\InvalidDefinition;

/**
 * @internal (experimental) Opt-in incremental linkage of a profile with dedupe (`dedupe.incremental: true` or a map): between two batch runs
 * the worker pulls the changed rows from the sidecar (`indexed_at`) and keeps clusters, pairs and the review queue current.
 *
 * `interval` seconds between two cycles of a worker; `slice` seconds a cycle may spend; `batch` rows per scan and events per transaction;
 * `overlap` seconds the pull reaches behind its watermark (transactions that committed late); `delete_every` seconds between two delete scans;
 * `max_backlog` events a tenant may have waiting before incremental parks it and a batch run is the cheaper way (null = 2 % of the rows, at
 * least 1 000, at most 100 000; 0 = unlimited).
 */
final readonly class Incremental
{
    public const array KEYS = ['interval', 'slice', 'batch', 'overlap', 'delete_every', 'max_backlog'];

    public function __construct(
        public int $interval = 5,
        public float $slice = 2.0,
        public int $batch = 50,
        public int $overlap = 300,
        public int $deleteEvery = 60,
        public ?int $maxBacklog = null,
    ) {
        $problems = [];
        if ($interval < 1) {
            $problems[] = 'dedupe.incremental: interval must be at least 1 second';
        }
        if ($slice <= 0.0) {
            $problems[] = 'dedupe.incremental: slice must be positive';
        }
        if ($batch < 1 || $batch > 10_000) {
            $problems[] = 'dedupe.incremental: batch must be between 1 and 10000';
        }
        if ($overlap < 0) {
            $problems[] = 'dedupe.incremental: overlap must not be negative';
        }
        if ($deleteEvery < 1) {
            $problems[] = 'dedupe.incremental: delete_every must be at least 1 second';
        }
        if ($maxBacklog !== null && $maxBacklog < 0) {
            $problems[] = 'dedupe.incremental: max_backlog must not be negative';
        }
        if ($problems !== []) {
            throw new InvalidDefinition('linkage profile', $problems);
        }
    }

    /** The backlog limit for a tenant of $rows rows (0 = no limit). */
    public function backlogLimit(int $rows): int
    {
        return $this->maxBacklog ?? max(1000, min(100_000, intdiv($rows * 2, 100)));
    }

    /** @param array<array-key, mixed>|bool $value */
    public static function parse(array|bool $value): ?self
    {
        if ($value === false) {
            return null;
        }
        $map = $value === true ? [] : $value;
        foreach (array_keys($map) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw new InvalidDefinition('', [sprintf('dedupe.incremental: unknown key "%s"; known: %s', $key, implode(', ', self::KEYS))]);
            }
        }
        $int = static fn(string $k, int $d): int => is_int($map[$k] ?? $d) ? ($map[$k] ?? $d) : throw new InvalidDefinition('', [sprintf('dedupe.incremental: %s must be an integer', $k)]);
        $slice = $map['slice'] ?? 2.0;
        $max = $map['max_backlog'] ?? null;
        if (!(is_int($slice) || is_float($slice)) || ($max !== null && !is_int($max))) {
            throw new InvalidDefinition('', ['dedupe.incremental: slice must be a number and max_backlog an integer']);
        }

        return new self($int('interval', 5), (float) $slice, $int('batch', 50), $int('overlap', 300), $int('delete_every', 60), $max);
    }
}
