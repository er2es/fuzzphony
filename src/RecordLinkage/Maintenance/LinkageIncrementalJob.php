<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Maintenance;

use Fuzzphony\Core\Sync\MaintenanceJob;
use Fuzzphony\RecordLinkage\Incremental\IncrementalRun;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @internal (experimental) The worker's incremental linkage job: for every profile with `dedupe.incremental` one cycle per tenant every `interval` seconds
 * (IncrementalRun::cycle(): the changed rows of the sidecar become events). A profile without it costs nothing: the job returns at once. A cycle takes at
 * most the profile's `slice` of time per tenant, and a profile's tenants are served round robin within one slice, so the queue sync and the other jobs
 * are never starved. Logs counts only (never a key); a failure is logged with its class and SQLSTATE and never stops the worker.
 */
final class LinkageIncrementalJob implements MaintenanceJob
{
    /** How long a profile's tenant list is reused (the list is a scan of the tenant column). */
    private const int TENANTS_TTL = 300;

    /** @var array<string, float> */
    private array $next = [];
    /** @var array<string, array{float, list<int|string>}> */
    private array $tenants = [];
    /** @var array<string, int> */
    private array $turn = [];
    /** @var array<string, string> the last parked reason reported per profile and tenant (a parked tenant is said once) */
    private array $said = [];
    /** @var \Closure(): float */
    private readonly \Closure $clock;
    private readonly LoggerInterface $logger;

    /** @param (\Closure(): float)|null $clock seconds (default microtime(true)) */
    public function __construct(private readonly IncrementalRun $run, ?LoggerInterface $logger = null, ?\Closure $clock = null)
    {
        $this->logger = $logger ?? new NullLogger();
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    #[\Override]
    public function run(): ?string
    {
        $lines = [];
        foreach ($this->run->profiles() as $name) {
            $now = ($this->clock)();
            if ($now < ($this->next[$name] ?? 0.0)) {
                continue;
            }
            $inc = $this->run->config($name);
            $this->next[$name] = $now + $inc->interval;
            try {
                $tenants = $this->tenantsOf($name, $now);
                $count = count($tenants);
                for ($i = 0, $turn = $this->turn[$name] ?? 0; $i < $count && ($this->clock)() - $now < $inc->slice; ++$i) {
                    $tenant = $tenants[($turn + $i) % $count];
                    $this->turn[$name] = ($turn + $i + 1) % $count;
                    $result = $this->run->cycle($name, $tenant === '' ? null : $tenant);
                    $label = sprintf('Linkage "%s" incremental%s', $name, $tenant === '' ? '' : ' (' . $tenant . ')');
                    if ($result->parked !== null) {
                        if (($this->said[$name . "\x1f" . $tenant] ?? null) !== $result->parked) {
                            $this->said[$name . "\x1f" . $tenant] = $result->parked;
                            $lines[] = sprintf('%s is parked: %s%s.', $label, $result->parked === 'backlog' ? 'the backlog of ' . $result->backlog . ' changes is above max_backlog, run fuzzphony:linkage:dedupe' : $result->parked, '');
                            $this->logger->warning('{label} parked: {why}', ['label' => $label, 'why' => $result->parked]);
                        }
                    } else {
                        unset($this->said[$name . "\x1f" . $tenant]);
                    }
                    if ($result->failures > 0) {
                        $lines[] = sprintf('%s: %d event(s) failed (%s).', $label, $result->failures, implode(', ', array_keys($result->failureClasses)));
                        $this->logger->error('{label}: {n} event(s) failed', ['label' => $label, 'n' => $result->failures]);
                    }
                    if ($result->changed() > 0) {
                        $shown = array_filter($result->counts, static fn(int $n): bool => $n > 0);
                        $this->logger->info('{label}: {events}', ['label' => $label, 'events' => $shown]);
                        $lines[] = sprintf('%s: %s.', $label, implode(', ', array_map(static fn(string $k, int $v): string => $v . ' ' . $k, array_keys($shown), $shown)));
                    }
                }
            } catch (\Throwable $e) {
                $why = IncrementalRun::describe($e);
                $this->logger->error('Linkage "{profile}" incremental cycle failed: {why}', ['profile' => $name, 'why' => $why]);
                $lines[] = sprintf('Linkage "%s" incremental cycle failed: %s', $name, $why);
            }
        }

        return $lines === [] ? null : implode(' ', $lines);
    }

    /** @return list<int|string> the tenants of a profile ('' = no tenant scoping) */
    private function tenantsOf(string $name, float $now): array
    {
        [$at, $list] = $this->tenants[$name] ?? [0.0, []];
        if ($now - $at >= self::TENANTS_TTL || $list === []) {
            $list = $this->run->tenants($name);
            $list = $list === [] && !$this->run->scoped($name) ? [''] : $list;
            $this->tenants[$name] = [$now, $list];
        }

        return $list;
    }
}
