<?php

declare(strict_types=1);

namespace Fuzzphony\Core\Sync;

/**
 * @internal A periodic job the worker runs between its queue cycles (the registry of jobs is Worker's constructor argument: record
 * linkage registers its retraining there, and later its dedupe schedule, only when `linkage:` is configured). A job decides itself
 * whether it is due; the worker calls it once per cycle (and once with --once), so it must return quickly when it is not.
 */
interface MaintenanceJob
{
    /**
     * @return string|null a one-line report when the job did something (or failed), null when it was not due or had nothing to do
     */
    public function run(): ?string;
}
