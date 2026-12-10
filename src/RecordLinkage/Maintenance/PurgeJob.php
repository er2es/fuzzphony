<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Maintenance;

use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Core\Sync\MaintenanceJob;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @internal (experimental) The worker's retention job (`fuzzphony.linkage.retention`, default on): at most one purge a day (per worker
 * process; a purge is idempotent, two workers only repeat the cheap counts), inside the optional window, looking every `interval`
 * seconds until it runs. Logs counts only (never a key); a failure is logged with its class and SQLSTATE and never stops the worker.
 */
final class PurgeJob implements MaintenanceJob
{
    private float $nextLook = 0.0;
    private float $lastPurge = -\INF;
    /** @var \Closure(): float */
    private readonly \Closure $clock;
    private readonly LoggerInterface $logger;

    /** @param (\Closure(): float)|null $clock seconds (default microtime(true)) */
    public function __construct(
        private readonly LinkagePrivacy $privacy,
        private readonly RetrainSchedule $schedule = new RetrainSchedule(config: 'fuzzphony.linkage.retention'),
        ?LoggerInterface $logger = null,
        ?\Closure $clock = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    #[\Override]
    public function run(): ?string
    {
        $now = ($this->clock)();
        if ($now < $this->nextLook || $now - $this->lastPurge < 86_400 || !$this->schedule->open($now)) {
            return null;
        }
        $this->nextLook = $now + $this->schedule->interval;
        try {
            $purged = $this->privacy->purge();
        } catch (\Throwable $e) {
            $why = ErrorSummary::forOperator($e, false);
            $this->logger->error('Linkage retention purge failed: {why}', ['why' => $why]);

            return sprintf('Linkage retention purge failed: %s', $why);
        }
        $this->lastPurge = $now;
        if ($purged === []) {
            return null;
        }
        $totals = [];
        foreach ($purged as $one) {
            foreach ($one['counts'] as $what => $n) {
                $totals[$what] = ($totals[$what] ?? 0) + $n;
            }
        }
        $totals = array_filter($totals, static fn(int $n): bool => $n > 0);
        $this->logger->info('Linkage retention purge: {counts}', ['counts' => $totals]);

        return sprintf('Linkage retention purge: %s.', implode(', ', array_map(static fn(string $k, int $v): string => sprintf('%d %s', $v, str_replace('_', ' ', $k)), array_keys($totals), $totals)));
    }
}
