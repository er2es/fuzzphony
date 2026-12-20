<?php

declare(strict_types=1);

namespace Fuzzphony\RecordLinkage\Dedupe;

use Fuzzphony\Core\Database\Connection;
use Fuzzphony\Core\Definition\IndexDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\Engine\Postgres\Schema\Names;
use Fuzzphony\RecordLinkage\Compare\Comparator as Working;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Exception\DedupeRefused;
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) One dedupe run of one profile and tenant: the phases of DedupeRun, their cursor and their stats. Built per call
 * of DedupeRun::run() (which holds the run's advisory lock).
 */
final readonly class DedupeTask
{
    private RunContext $x;

    /**
     * @param array<string, Working>    $comparators
     * @param \Closure(): Weights       $weights
     * @param (\Closure(string, int): void)|null $progress
     */
    public function __construct(
        Connection $connection,
        Names $names,
        ProfileDefinition $profile,
        Dedupe $dedupe,
        IndexDefinition $index,
        bool|int|float|string|null $tenant,
        string $tenantKey,
        LocalePack $pack,
        array $comparators,
        \Closure $weights,
        DedupeOptions $options,
        ?\Closure $progress,
        Pepper $pepper = new Pepper(),
    ) {
        $this->x = new RunContext($connection, $names, $profile, $dedupe, $index, $tenant, $tenantKey, $pack, $comparators, $weights, $options, $progress, $pepper);
    }

    /**
     * The child of a parallel run: scores one partition of the unfinished run (the parent holds the run's lock and has set it up).
     *
     * @throws DedupeRefused there is no run in its score phase under the weights it started with
     */
    public function scorePart(ScorePartition $part): void
    {
        $open = $this->x->connection->fetchAll(
            sprintf("SELECT run_id, weights_version, CAST(cursor AS text) AS cursor FROM %s WHERE tenant = :t AND status = 'running' ORDER BY run_id DESC LIMIT 1", $this->x->t('runs')),
            ['t' => $this->x->tenantKey],
        )[0] ?? throw new DedupeRefused('No running dedupe run to score a partition of.');
        $this->x->model = ($this->x->weights)();
        $this->x->run = Coerce::int($open['run_id']);
        $this->x->cursor = RunContext::decode(Coerce::str($open['cursor']));
        if (($this->x->cursor['phase'] ?? null) !== 'score' || Coerce::int($open['weights_version']) !== $this->x->model->version) {
            throw new DedupeRefused('The dedupe run is not in its score phase under the active weights.');
        }
        new ScorePhase($this->x)->runPart($part);
    }

    public function execute(): DedupeResult
    {
        $ledger = new RunLedger($this->x);
        $ledger->open();
        try {
            foreach (['keys', 'pairs', 'score', 'cluster', 'swap'] as $phase) {
                if ($this->x->cursor['phase'] !== $phase) {
                    continue;
                }
                $started = hrtime(true);
                match ($phase) {
                    'keys' => new KeyPhase($this->x)->run(),
                    'pairs' => new PairPhase($this->x)->run(),
                    'score' => new ScorePhase($this->x)->run(),
                    'cluster' => new ClusterPhase($this->x)->run(),
                    'swap' => new SwapPhase($this->x)->run(),
                };
                $seconds = is_array($this->x->stats['seconds'] ?? null) ? $this->x->stats['seconds'] : [];
                $seconds[$phase] = round(Coerce::float($seconds[$phase] ?? 0.0) + (hrtime(true) - $started) / 1e9, 3);
                $this->x->stats['seconds'] = $seconds;
                $this->x->save();
            }
        } catch (\Throwable $e) {
            try {
                $ledger->failed($e);
                // @codeCoverageIgnoreStart
            } catch (\Throwable) {
                // the run's own failure is the one to report, not the one of the bookkeeping that follows it
            }
            // @codeCoverageIgnoreEnd

            throw $e;
        }

        return new DedupeResult($this->x->profile->name, $this->x->tenantKey, $this->x->run, $this->x->options->dryRun ? 'dry_run' : 'done', $this->x->stats);
    }

}
