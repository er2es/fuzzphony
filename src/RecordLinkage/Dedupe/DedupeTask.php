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
use Fuzzphony\RecordLinkage\Locale\LocalePack;
use Fuzzphony\RecordLinkage\Privacy\Pepper;
use Fuzzphony\RecordLinkage\Weights\Weights;

/**
 * @internal (experimental) One dedupe run of one profile and tenant: the phases of DedupeRun, their cursor and their stats. Built per call
 * of DedupeRun::run() (which holds the run's advisory lock).
 */
final class DedupeTask
{
    private readonly RunContext $x;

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
                    'keys' => (new KeyPhase($this->x))->run(),
                    'pairs' => (new PairPhase($this->x))->run(),
                    'score' => (new ScorePhase($this->x))->run(),
                    'cluster' => (new ClusterPhase($this->x))->run(),
                    'swap' => (new SwapPhase($this->x))->run(),
                };
                $seconds = is_array($this->x->stats['seconds'] ?? null) ? $this->x->stats['seconds'] : [];
                $seconds[$phase] = round(Coerce::float($seconds[$phase] ?? 0.0) + (hrtime(true) - $started) / 1e9, 3);
                $this->x->stats['seconds'] = $seconds;
                $this->x->save();
            }
        } catch (\Throwable $e) {
            $ledger->failed($e);

            throw $e;
        }

        return new DedupeResult($this->x->profile->name, $this->x->tenantKey, $this->x->run, $this->x->options->dryRun ? 'dry_run' : 'done', $this->x->stats);
    }

    // ---------------------------------------------------------------------------------------------------------------------- K keys


    // --------------------------------------------------------------------------------------------------------------------- P pairs


    // --------------------------------------------------------------------------------------------------------------------- S score



    // ------------------------------------------------------------------------------------------------------------------- C cluster



    // ---------------------------------------------------------------------------------------------------------------------- R swap





}
