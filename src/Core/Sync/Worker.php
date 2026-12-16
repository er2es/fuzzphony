<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Sync;

use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Engine\Engine;
use Fuzzphony\Core\Exception\RebuildAlreadyRunning;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Support\ErrorSummary;

/**
 * @internal Drains the sync queue. Run it long-lived (supervisor/systemd) or with runOnce() from cron
 * on hosts without long-running processes.
 */
final class Worker
{
    /** Seconds before a failed rebuild job is tried again by the same worker; doubles per failure in a row, up to BACKOFF_MAX. */
    /** The queue and log gauges (they count rows) are sampled at most this often per index, in seconds. */
    private const int GAUGE_INTERVAL = 15;
    private const int BACKOFF = 60;
    private const int BACKOFF_MAX = 3_600;

    /** Batches one index may take in a row before the next index has its turn. */
    private const int MAX_BATCHES_PER_TURN = 10;

    private bool $stop = false;
    private readonly Reindexer $reindexer;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** @var array<string, array{int, float}> the current back-off (seconds) and when to try again, by index name */
    private array $backoff = [];

    /** @var array<string, \Throwable> */
    private array $failures = [];

    /** @var array<string, array{int, float}> the back-off (seconds) and when to process this queue again, by index name */
    private array $queueBackoff = [];
    /** @var array<string, float> when the gauges of an index were last sampled */
    private array $gaugedAt = [];

    /** @var array<string, \Throwable> */
    private array $queueFailures = [];

    /** @var list<string> what the maintenance jobs reported in the last runOnce() (or run() cycle) */
    private array $jobReports = [];

    private bool $jobFailed = false;

    /** @var int connection-class queue failures in a row (no batch got through in between) */
    private int $connectionFailures = 0;

    private bool $connectionLost = false;

    /**
     * @param (\Closure(): float)|null $clock seconds, for the rebuild back-off (default microtime(true))
     * @param list<MaintenanceJob>     $jobs  the job registry: run after each cycle (and once after runOnce()); empty unless an optional feature (record linkage's retraining) adds one
     * @param int                      $maxConnectionFailures after this many connection-class failures in a row (SQLSTATE class 08, 57P01-03: the server went away) run() stops and
     *                                                        connectionLost() is true, so the command exits non-zero and a supervisor restarts the process with a fresh connection
     */
    public function __construct(
        private readonly Engine $engine,
        ?\Closure $clock = null,
        private readonly MetricsCollector $metrics = new NullMetricsCollector(),
        private readonly array $jobs = [],
        private readonly int $maxConnectionFailures = 5,
    ) {
        $this->reindexer = new Reindexer($engine);
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * Processes every index until all queues are empty. A full rebuild a TRUNCATE requested runs
     * first and counts as one item. A rebuild that fails never stops the worker: the job stays
     * queued, the failure is recorded for the doctor and listed by rebuildFailures(), and the
     * index's queued ids and the other indexes are processed as usual. The indexes take turns of
     * at most MAX_BATCHES_PER_TURN batches, so a busy index never starves the others, and stop()
     * ends the drain after the batch in progress.
     *
     * @param list<IndexDefinition> $indexes
     *
     * @return int processed items
     */
    public function runOnce(array $indexes, int $batchSize = 500): int
    {
        $processed = $this->drain($indexes, $batchSize, null, true);
        $this->maintain();

        return $processed;
    }

    /**
     * The one-line reports of the maintenance jobs that did something (or failed) in the last runOnce() or run() cycle. A job that throws
     * never stops the worker: the failure is reported here and the next cycle goes on.
     *
     * @return list<string>
     */
    public function jobReports(): array
    {
        return $this->jobReports;
    }

    /** Whether a maintenance job threw in the last runOnce() (or run() cycle): the command exits non-zero. */
    public function jobFailed(): bool
    {
        return $this->jobFailed;
    }

    private function maintain(): void
    {
        $this->jobReports = [];
        $this->jobFailed = false;
        foreach ($this->jobs as $job) {
            if (!$this->keepRunning()) {
                break;
            }
            try {
                $report = $job->run();
            } catch (\Throwable $e) {
                $this->metrics->increment('fuzzphony.worker.job_failures');
                $this->jobFailed = true;
                $report = sprintf('A maintenance job (%s) failed: %s', $job::class, ErrorSummary::describe($e));
            }
            if ($report !== null) {
                $this->jobReports[] = $report;
            }
        }
    }

    /**
     * @param list<IndexDefinition> $indexes
     * @param float|null            $deadline   when ($this->clock)() reaches it, the drain ends after the batch in progress
     * @param bool                  $untilEmpty false: one turn per index (a run() cycle), so a busy index cannot keep the cycle from
     *                                          looking for requested rebuilds and reporting; true: until every queue is empty
     */
    private function drain(array $indexes, int $batchSize, ?float $deadline, bool $untilEmpty): int
    {
        $this->failures = [];
        $this->queueFailures = [];
        $total = 0;
        /** @var array<string, IndexDefinition> $busy the indexes whose turn ended with work possibly left */
        $busy = [];
        /** @var array<string, int> $drained */
        $drained = [];
        $halt = false;
        foreach ($indexes as $index) {
            if ($halt || !$this->keepRunning()) {
                break;
            }
            $total += $this->rebuildIfRequested($index);
            if (($this->gaugedAt[$index->name] ?? -INF) + self::GAUGE_INTERVAL <= ($this->clock)()) {
                $this->gaugedAt[$index->name] = ($this->clock)();
                $this->metrics->gauge('fuzzphony.queue.depth', (float) $this->engine->queueSize($index), ['index' => $index->name]);
                foreach ($this->engine->operationalStats($index) as $gauge => $value) {
                    $this->metrics->gauge($gauge, $value, ['index' => $index->name]);
                }
            }
            if (($this->queueBackoff[$index->name][1] ?? 0.0) > ($this->clock)()) {
                continue; // its queue failed a moment ago: the other indexes go on, this one is tried again after the back-off
            }
            $drained[$index->name] = 0;
            $busy[$index->name] = $index;
            [$done, $halt] = $this->turn($index, $batchSize, $deadline, $busy, $drained);
            $total += $done;
        }
        while ($untilEmpty && $busy !== [] && !$halt && $this->keepRunning()) {
            foreach ($busy as $index) {
                [$done, $halt] = $this->turn($index, $batchSize, $deadline, $busy, $drained);
                $total += $done;
                if ($halt) {
                    break;
                }
            }
        }
        foreach ($drained as $name => $count) {
            if ($count > 0) {
                $this->metrics->increment('fuzzphony.queue.processed', ['index' => $name], $count);
            }
        }

        return $total;
    }

    /**
     * Up to MAX_BATCHES_PER_TURN batches of one index; an index whose queue turned out empty leaves $busy.
     * Stop and the deadline are checked after a batch that did work (so every run makes progress,
     * even with a time limit of 0); the second value is true when they say stop.
     *
     * @param array<string, IndexDefinition> $busy
     * @param array<string, int>             $drained
     *
     * @return array{int, bool} the items processed and whether the drain must end
     */
    private function turn(IndexDefinition $index, int $batchSize, ?float $deadline, array &$busy, array &$drained): array
    {
        $turn = 0;
        for ($batches = 0; $batches < self::MAX_BATCHES_PER_TURN; ++$batches) {
            try {
                $processed = $this->engine->processQueue($index, $batchSize);
            } catch (\Throwable $e) {
                // the batch stays queued; this index waits (back-off) and the others have their turns
                $this->queueFailed($index, $e);
                unset($busy[$index->name]);

                break;
            }
            $this->connectionFailures = 0; // the connection works
            if ($processed <= 0) {
                unset($busy[$index->name]);

                break;
            }
            unset($this->queueBackoff[$index->name]);
            $turn += $processed;
            $drained[$index->name] += $processed;
            if (!$this->mayContinue($deadline)) {
                return [$turn, true];
            }
        }

        return [$turn, false];
    }

    private function mayContinue(?float $deadline): bool
    {
        return $this->keepRunning() && ($deadline === null || ($this->clock)() < $deadline);
    }

    private function queueFailed(IndexDefinition $index, \Throwable $e): void
    {
        $this->queueFailures[$index->name] = $e;
        if (self::connectionClass($e) && ++$this->connectionFailures >= $this->maxConnectionFailures) {
            $this->connectionLost = true;
            $this->stop();
        } elseif (!self::connectionClass($e)) {
            $this->connectionFailures = 0;
        }
        $this->metrics->increment('fuzzphony.worker.queue_failures', ['index' => $index->name]);
        $this->backOff($this->queueBackoff, $index->name);
    }

    /** Whether run() stopped because the database connection kept failing (the process should be restarted). */
    public function connectionLost(): bool
    {
        return $this->connectionLost;
    }

    /** The server went away: connection exception (class 08), or shutdown / crash / "cannot connect now" (57P01-57P03). */
    private static function connectionClass(\Throwable $e): bool
    {
        $state = ErrorSummary::sqlState($e);

        return $state !== null && (str_starts_with($state, '08') || in_array($state, ['57P01', '57P02', '57P03'], true));
    }

    /**
     * BACKOFF seconds after the first failure, doubling per failure in a row up to BACKOFF_MAX.
     *
     * @param array<string, array{int, float}> $table
     */
    private function backOff(array &$table, string $name): void
    {
        $delay = isset($table[$name]) ? min(self::BACKOFF_MAX, 2 * $table[$name][0]) : self::BACKOFF;
        $table[$name] = [$delay, ($this->clock)() + $delay];
    }

    /**
     * The queues that could not be processed in the last runOnce() (or run() cycle), by index name: the items stay queued, the index
     * is tried again after a back-off (60 s, doubling to an hour) and the other indexes were processed as usual.
     *
     * @return array<string, \Throwable>
     */
    public function queueFailures(): array
    {
        return $this->queueFailures;
    }

    /**
     * The rebuilds that failed in the last runOnce() (or run() cycle), by index name.
     *
     * @return array<string, \Throwable>
     */
    public function rebuildFailures(): array
    {
        return $this->failures;
    }

    /**
     * A TRUNCATE that needs a full resync queued one rebuild. It runs like a full reindex, next to
     * the live index; the TRUNCATE established that the rows are gone, so an empty source empties
     * the index (pruneEmpty). While another run holds the index's rebuild lock the request stays
     * for the next cycle: that run may have read the table before the TRUNCATE. After a failure
     * this worker waits BACKOFF seconds before it tries that index's job again, doubling per
     * failure in a row.
     */
    private function rebuildIfRequested(IndexDefinition $index): int
    {
        if (($this->backoff[$index->name][1] ?? 0.0) > ($this->clock)()) {
            return 0;
        }
        $sources = [];
        if (!$this->engine->rebuildRequested($index)) {
            // a TRUNCATE of a table one source of a multi-source index reads asks for that source only
            $sources = $index->isMultiSource() ? $this->engine->rebuildRequestedSources($index) : [];
            if ($sources === []) {
                return 0;
            }
        }
        $current = null;
        try {
            if ($sources === []) {
                $this->reindexer->run($index, new ReindexOptions(pruneEmpty: true));
            }
            foreach ($sources as $source) {
                $current = $source;
                $result = $this->reindexer->run($index->withOnlySource($source), new ReindexOptions(pruneEmpty: true));
                $this->metrics->increment('fuzzphony.reindex.documents', ['index' => $index->name, 'source' => $source], $result->written);
            }
        } catch (RebuildAlreadyRunning) {
            return 0;
        } catch (\Throwable $e) {
            $this->failed($index, $e);
            if ($current !== null) {
                $this->metrics->increment('fuzzphony.worker.source_rebuild_failures', ['index' => $index->name, 'source' => $current]);
            }

            return 0;
        }
        unset($this->backoff[$index->name]);

        return 1;
    }

    private function failed(IndexDefinition $index, \Throwable $e): void
    {
        $this->failures[$index->name] = $e;
        $this->metrics->increment('fuzzphony.worker.rebuild_failures', ['index' => $index->name]);
        $this->backOff($this->backoff, $index->name);
        if (ErrorSummary::isDataError($e)) {
            // a bad source row stays bad until someone fixes it: every minute would scan the whole source again and again, so it waits the longest back-off at once
            $this->backoff[$index->name] = [self::BACKOFF_MAX, ($this->clock)() + self::BACKOFF_MAX];
        }
        try {
            $this->engine->recordRebuildFailure($index, ErrorSummary::forOperator($e, false));
        } catch (\Throwable) {
            // the rebuild's failure is the one to report
        }
    }

    /**
     * @param list<IndexDefinition>                         $indexes
     * @param callable(int $processed): void|null $onCycle
     */
    public function run(array $indexes, int $batchSize = 500, float $idleSleepSeconds = 1.0, ?int $timeLimitSeconds = null, ?callable $onCycle = null): int
    {
        $deadline = $timeLimitSeconds === null ? null : ($this->clock)() + $timeLimitSeconds;
        $total = 0;
        $this->stop = false;
        $this->connectionLost = false;
        $this->connectionFailures = 0;
        while ($this->keepRunning()) {
            $processed = $this->drain($indexes, $batchSize, $deadline, false);
            $total += $processed;
            $this->maintain();
            if ($onCycle !== null) {
                $onCycle($processed);
            }
            if ($deadline !== null && ($this->clock)() >= $deadline) {
                break;
            }
            if ($processed === 0) {
                usleep((int) ($idleSleepSeconds * 1_000_000));
            }
        }

        return $total;
    }

    /** Graceful shutdown (e.g. from a SIGTERM handler): finishes the current batch. */
    public function stop(): void
    {
        $this->stop = true;
    }

    /** Behind a method call so PHPStan does not "prove" this loop condition constant: $stop is mutated asynchronously by a signal handler. */
    private function keepRunning(): bool
    {
        return !$this->stop;
    }
}
