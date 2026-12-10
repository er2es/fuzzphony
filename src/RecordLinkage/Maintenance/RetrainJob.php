<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Maintenance;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Core\Sync\MaintenanceJob;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Exception\TrainingRefused;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainingResult;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\Freshness;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @internal (experimental) The worker's retraining job: when the doctor's condition holds (Freshness: rows without weights, a changed
 * profile, a row count 25 % off), inside the window and under max_per_day, it trains the profile (the tenant) like
 * `fuzzphony:linkage:train` does. One training at a time per profile and tenant (the store's advisory lock; one training per call);
 * a run that did not converge is stored but not activated; a failure is logged (class, SQLSTATE, never row values) and never stops the worker.
 * The version is marked `stats.trigger = auto`, which is what max_per_day counts and the doctor shows.
 */
final class RetrainJob implements MaintenanceJob
{
    public const string TRIGGER = 'auto';

    private float $nextLook = 0.0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private readonly LoggerInterface $logger;

    /** @param (\Closure(): float)|null $clock seconds (default microtime(true)) */
    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        private readonly Trainer $trainer,
        private readonly WeightsStore $store,
        private readonly Freshness $freshness,
        private readonly ProfileRegistry $profiles,
        private readonly RetrainSchedule $schedule = new RetrainSchedule(),
        private readonly TrainOptions $options = new TrainOptions(),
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
        if ($now < $this->nextLook || !$this->schedule->open($now)) {
            return null;
        }
        $this->nextLook = $now + $this->schedule->interval;
        try {
            if (!$this->store->exists()) {
                return null;
            }
            foreach ($this->profiles->all() as $profile) {
                $report = $this->retrain($profile->name, $now);
                if ($report !== null) {
                    $this->nextLook = 0.0; // more may be due (the next cycle looks again; max_per_day and the window cap it)

                    return $report;
                }
            }
        } catch (\Throwable $e) {
            return $this->failed('the check', $e);
        }

        return null;
    }

    /** At most one training of this profile: the first due tenant that is not capped and not already being trained. */
    private function retrain(string $name, float $now): ?string
    {
        $index = $this->fuzzphony->definition($this->profiles->get($name)->index);
        try {
            $versions = $this->store->versions($name);
        } catch (\JsonException|FuzzphonyException $e) {
            return $this->failed(sprintf('reading the weights of "%s"', $name), $e);
        }
        $due = $this->freshness->assess($this->profiles->get($name), $index, $versions)->due();
        if ($due === []) {
            return null;
        }
        $tenants = [];
        foreach ($index->tenant === null ? [null] : $this->trainer->tenants($name) as $tenant) {
            $tenants[$this->trainer->tenantKey($name, $tenant)] = $tenant;
        }
        foreach ($due as $key) {
            if (!array_key_exists($key, $tenants) || $this->today($versions, $key, $now) >= $this->schedule->maxPerDay) {
                continue;
            }
            try {
                $report = $this->train($name, $key, $tenants[$key]);
            } catch (TrainingRefused $e) {
                $this->logger->info('Linkage retraining skipped: {reason}', ['profile' => $name, 'tenant' => $key, 'reason' => $e->getMessage()]);

                continue;
            } catch (\Throwable $e) {
                $report = $this->failed(sprintf('the retraining of "%s"', $name), $e);
            }

            return $report;
        }

        return null;
    }

    private function train(string $name, string $key, int|string|null $tenant): string
    {
        $started = hrtime(true);
        $result = $this->store->exclusively($name, $key, fn(): TrainingResult => $this->trainer->train($name, $tenant, $this->options));
        $converged = $result->stats['converged'];
        $result = new TrainingResult($result->profile, $result->index, $result->tenantKey, $result->model, $result->hashes, $result->rows, $result->seed, [...$result->stats, 'trigger' => self::TRIGGER]);
        $version = $this->store->save($result, $converged);
        $seconds = (hrtime(true) - $started) / 1e9;
        $context = ['profile' => $name, 'tenant' => $key, 'version' => $version, 'rows' => $result->rows, 'converged' => $converged, 'seconds' => round($seconds, 1)];
        if (!$converged) {
            $this->logger->warning('Linkage retraining stored version {version} of "{profile}" but did not activate it: EM did not converge.', $context);

            return sprintf('Retrained "%s"%s: version %d stored, NOT activated (EM did not converge); the active version is unchanged.', $name, $key === '' ? '' : ' (' . $key . ')', $version);
        }
        $this->logger->info('Linkage retraining activated version {version} of "{profile}".', $context);

        return sprintf('Retrained "%s"%s: version %d activated (%d rows, %.1f s).', $name, $key === '' ? '' : ' (' . $key . ')', $version, $result->rows, $seconds);
    }

    /**
     * @param list<array{tenant: string, trained_at: string, stats: array<array-key, mixed>, ...}> $versions
     */
    private function today(array $versions, string $key, float $now): int
    {
        $count = 0;
        foreach ($versions as $v) {
            if ($v['tenant'] === $key && ($v['stats']['trigger'] ?? null) === self::TRIGGER && is_string($v['trained_at']) && (int) strtotime($v['trained_at']) > $now - 86_400) {
                ++$count;
            }
        }

        return $count;
    }

    /** Only the class and SQLSTATE of a database failure: the driver's message can carry values. */
    private function failed(string $what, \Throwable $e): string
    {
        $why = ErrorSummary::forOperator($e, false);
        $this->logger->error('Linkage retraining failed in {what}: {why}', ['what' => $what, 'why' => $why]);

        return sprintf('Linkage retraining failed in %s: %s', $what, $why);
    }
}
