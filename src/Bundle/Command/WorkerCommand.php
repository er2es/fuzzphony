<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Observability\MetricsCollector;
use Fuzzphony\Core\Observability\NullMetricsCollector;
use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Core\Sync\MaintenanceJob;
use Fuzzphony\Core\Sync\Worker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal The fuzzphony:worker console command; its CLI is public, the class is not. */
#[AsCommand(name: 'fuzzphony:worker', description: 'Process the sync queue (long-running, or --once from cron)')]
final class WorkerCommand extends Command implements SignalableCommandInterface
{
    private ?Worker $worker = null;

    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        private readonly int $batchSize = 500,
        private readonly float $idleSleep = 1.0,
        private readonly MetricsCollector $metrics = new NullMetricsCollector(),
        /** @var list<MaintenanceJob> the job registry (the container adds the retraining job only when `linkage:` is configured) */
        private readonly array $jobs = [],
        /** @internal a test seam for the worker's back-off clock (default: the real clock, a 60 s first back-off) */
        private readonly ?\Closure $clock = null,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('index', 'i', InputOption::VALUE_REQUIRED, 'Only this index (default: all queue-mode indexes)')
            ->addOption('once', null, InputOption::VALUE_NONE, 'Drain the queue once and exit (cron-friendly)')
            ->addOption('time-limit', 't', InputOption::VALUE_REQUIRED, 'Stop after this many seconds (let supervisor restart it)')
            ->addOption('memory-limit', null, InputOption::VALUE_REQUIRED, 'Stop after the cycle in which memory use exceeded this (e.g. 128M; let supervisor restart it)')
            ->addOption('batch', 'b', InputOption::VALUE_REQUIRED, 'Queue items per batch');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $indexes = array_values(array_filter(
            IndexArgument::resolve($this->fuzzphony, $input),
            static fn($index): bool => $index->sync === SyncMode::Queue,
        ));
        if ($indexes === [] && $this->jobs === []) {
            $io->note('No index uses the "queue" sync mode; nothing to do.');

            return Command::SUCCESS;
        }
        $batch = is_string($input->getOption('batch')) ? max(1, (int) $input->getOption('batch')) : $this->batchSize;
        $worker = $this->worker = new Worker($this->fuzzphony->engine(), clock: $this->clock, metrics: $this->metrics, jobs: $this->jobs);
        $errors = $io->getErrorStyle();
        $report = static function () use ($worker, $errors): bool {
            foreach ($worker->rebuildFailures() as $name => $failure) {
                $errors->writeln(sprintf('<error>The full rebuild of "%s" a TRUNCATE queued failed; the job stays queued (see the doctor): %s</error>', $name, ErrorSummary::describe($failure)));
            }

            foreach ($worker->queueFailures() as $name => $failure) {
                $errors->writeln(sprintf('<error>The queue of "%s" could not be processed; its items stay queued and the other indexes went on (see the doctor): %s</error>', $name, ErrorSummary::describe($failure)));
            }

            foreach ($worker->jobReports() as $line) {
                $errors->writeln($line);
            }

            return $worker->rebuildFailures() !== [] || $worker->queueFailures() !== [];
        };

        if ($input->getOption('once') === true) {
            $processed = $worker->runOnce($indexes, $batch);
            $io->writeln(sprintf('Processed %d queued item(s).', $processed));

            return $report() || $worker->jobFailed() ? Command::FAILURE : Command::SUCCESS;
        }

        $limit = $input->getOption('time-limit');
        $memoryLimit = self::bytes($input->getOption('memory-limit'));
        $io->writeln(sprintf('Worker started for: %s (Ctrl+C / SIGTERM stops gracefully)', $indexes === [] ? 'maintenance jobs only' : implode(', ', array_map(static fn($i): string => $i->name, $indexes))));
        $jobFailed = false;
        $total = $worker->run($indexes, $batch, $this->idleSleep, is_string($limit) ? (int) $limit : null, static function (int $processed) use ($output, $report, $worker, $memoryLimit, &$jobFailed): void {
            $report();
            $jobFailed = $jobFailed || $worker->jobFailed();
            if ($processed > 0 && $output->isVerbose()) {
                $output->writeln(sprintf('[%s] %d item(s)', date('H:i:s'), $processed));
            }
            if ($memoryLimit !== null && memory_get_usage() > $memoryLimit) {
                $output->writeln(sprintf('Memory use %d bytes exceeded --memory-limit; stopping.', memory_get_usage()));
                $worker->stop();
            }
        });
        $io->writeln(sprintf('Stopped after %d item(s).', $total));

        if ($worker->connectionLost()) {
            $errors->writeln('<error>The database connection kept failing; exiting so that a supervisor restarts the worker.</error>');

            return Command::FAILURE;
        }

        return $jobFailed ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return list<int> */
    #[\Override]
    public function getSubscribedSignals(): array
    {
        return \defined('SIGTERM') ? [\SIGTERM, \SIGINT, \SIGQUIT] : [];
    }

    #[\Override]
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->worker?->stop();

        return false; // keep running until the current batch is finished
    }

    /** "128M", "1G", "512K" or plain bytes; null without the option. */
    private static function bytes(mixed $limit): ?int
    {
        if (!is_string($limit)) {
            return null;
        }
        if (preg_match('/^(\d+)([KMG]?)$/i', $limit, $m) !== 1) {
            throw new InvalidOptionException(sprintf('--memory-limit takes bytes or a number with K, M or G (128M), "%s" given.', $limit));
        }

        return (int) $m[1] * match (strtoupper($m[2])) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };
    }
}
