<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Dedupe\DedupeOptions;
use Fuzzphony\RecordLinkage\Dedupe\DedupeResult;
use Fuzzphony\RecordLinkage\Dedupe\DedupeRun;
use Fuzzphony\RecordLinkage\Dedupe\ScorePartition;
use Fuzzphony\RecordLinkage\Definition\Dedupe;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) The fuzzphony:linkage:dedupe console command: a batch dedupe run of a profile (per tenant on a tenant-scoped
 * index), as system with the admin connection. Prints counts only, never a value.
 */
#[AsCommand(name: 'fuzzphony:linkage:dedupe', description: '(experimental) Group the rows of a linkage profile\'s index into clusters of the same entity (batch run)')]
final class LinkageDedupeCommand extends Command
{
    public function __construct(
        private readonly DedupeRun $dedupe,
        private readonly ProfileRegistry $profiles,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe: in its definition)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Only this tenant (default on a tenant-scoped index: every tenant, one run each)')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Rows per key batch and pairs per scoring batch (each commits with the cursor)', '20000')
            ->addOption('resume', null, InputOption::VALUE_NONE, 'Continue an unfinished run where it stopped')
            ->addOption('restart', null, InputOption::VALUE_NONE, 'Discard an unfinished run and start again')
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Score the candidate pairs in this many child processes (same output; default: the dedupe.workers of the profile, else 1)')
            ->addOption('score-part', null, InputOption::VALUE_REQUIRED, 'Internal: the child process of --workers scores partition i/N of the running run')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Run every phase but the swap: print the numbers, keep the live clusters')
            ->setHelp(<<<'HELP'
                Readers (clusters, review queue) keep seeing the last completed run until the new one is swapped in, in one transaction.
                An interrupted run (killed, a failure) is continued with <info>--resume</info>; it gives the same clusters as an uninterrupted run.

                  <info>bin/console fuzzphony:linkage:dedupe person</info>
                  <info>bin/console fuzzphony:linkage:dedupe person --resume</info>
                  <info>bin/console fuzzphony:linkage:dedupe person --workers=4</info>

                <info>--workers=N</info> scores the candidate pairs in N child processes of this console command (N + 1 database connections, about the
                memory of one run each); the clusters, ids and review queue are the same as with one process. An interrupted parallel run continues with
                <info>--resume</info>, which scores only the unfinished partitions.
                HELP);
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys(array_filter($this->profiles->all(), static fn($p): bool => $p->dedupe !== null)));
        }
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profile = Coerce::str($input->getArgument('profile'));
        $batch = $input->getOption('batch');
        if (!is_string($batch) || preg_match('/^[1-9]\d{0,6}$/', $batch) !== 1) {
            $io->error('--batch takes a positive number.');

            return Command::INVALID;
        }
        $tenant = $input->getOption('tenant');
        $workers = $input->getOption('workers');
        if ($workers !== null && (!is_string($workers) || preg_match('/^[1-9]\d?$/', $workers) !== 1)) {
            $io->error('--workers takes a number from 1 to ' . DedupeOptions::MAX_WORKERS . '.');

            return Command::INVALID;
        }
        try {
            $part = $input->getOption('score-part');
            if (is_string($part)) { // a child of --workers: scores one partition of the running run, prints nothing
                $this->dedupe->scorePart($profile, is_string($tenant) ? $tenant : null, ScorePartition::parse($part), new DedupeOptions((int) $batch));

                return Command::SUCCESS;
            }
            $configured = $this->profiles->get($profile)->dedupe;
            $count = $workers === null ? ($configured === null ? 1 : $configured->workers) : (int) $workers;
            $argv = $_SERVER['argv'] ?? [];
            $first = is_array($argv) && is_string($argv[0] ?? null) ? $argv[0] : '';
            $real = realpath($first);
            $script = $real === false ? $first : $real;
            $tenants = is_string($tenant) ? [$tenant] : $this->dedupe->tenants($profile);
            $progress = $output->isVerbose() ? static function (string $phase, int $done) use ($io): void {
                $io->writeln(sprintf('  %s: %d', $phase, $done));
            } : null;
            foreach ($tenants === [] ? [null] : $tenants as $each) {
                $options = new DedupeOptions(
                    (int) $batch,
                    $input->getOption('resume') === true,
                    $input->getOption('restart') === true,
                    $input->getOption('dry-run') === true,
                    $count,
                    $count > 1 ? static fn(int $p, int $of): array => [
                        \PHP_BINARY, $script, 'fuzzphony:linkage:dedupe', $profile, ...($each === null ? [] : ['--tenant=' . $each]),
                        '--batch=' . $batch, '--score-part=' . ($p + 1) . '/' . $of, '--no-interaction',
                    ] : null,
                    $configured === null ? Dedupe::WORKER_TIMEOUT : $configured->workerTimeout,
                );
                $this->report($io, $this->dedupe->run($profile, $each, $options, $progress), $each);
            }
        } catch (FuzzphonyException $e) {
            // a --score-part child's stdout is discarded by the parent: its refusal goes to stderr, which the parent shows
            ($input->getOption('score-part') === null ? $io : $io->getErrorStyle())->error($e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function report(SymfonyStyle $io, DedupeResult $result, int|string|null $tenant): void
    {
        $s = $result->stats;
        $io->section(sprintf('Linkage "%s"%s: run #%d %s', $result->profile, $tenant === null ? '' : ' tenant ' . $tenant, $result->runId, $result->status));
        $histogram = is_array($s['histogram'] ?? null) ? $s['histogram'] : [];
        $seconds = is_array($s['seconds'] ?? null) ? $s['seconds'] : [];
        $io->definitionList(
            ['rows' => (string) Coerce::int($s['rows'] ?? 0)],
            ['candidate pairs' => sprintf('%d (giant blocks %d, skipped %d)', Coerce::int($s['candidates'] ?? 0), Coerce::int($s['giant_blocks'] ?? 0), Coerce::int($s['giant_blocks_skipped'] ?? 0))],
            ['pairs stored' => sprintf('%d of %d scored (edges %d, vetoes %d)', Coerce::int($s['pairs_stored'] ?? 0), Coerce::int($s['pairs_scored'] ?? 0), Coerce::int($s['edges'] ?? 0), Coerce::int($s['vetoes'] ?? 0))],
            ['clusters' => sprintf('%d with %d rows, largest %d', Coerce::int($s['clusters'] ?? 0), Coerce::int($s['clustered_rows'] ?? 0), Coerce::int($s['largest_cluster'] ?? 0))],
            ['sizes' => implode(' ', array_map(static fn(int|string $size, mixed $n): string => $size . ':' . Coerce::int($n), array_keys($histogram), $histogram))],
            ['guard cuts' => (string) Coerce::int($s['guard_cuts'] ?? 0)],
            ['review queue' => (string) Coerce::int($s['review'] ?? 0)],
            ['decisions' => sprintf('%d (conflicts %d, changed rows %d, suspended %d, orphan %d)', Coerce::int($s['decisions'] ?? 0), Coerce::int($s['decision_conflicts'] ?? 0), Coerce::int($s['decisions_changed'] ?? 0), Coerce::int($s['decisions_suspended'] ?? 0), Coerce::int($s['decisions_orphan'] ?? 0))],
            ['cluster ids' => sprintf('kept %d, new %d, retired %d', Coerce::int($s['ids_kept'] ?? 0), Coerce::int($s['ids_new'] ?? 0), Coerce::int($s['ids_retired'] ?? 0))],
            ['seconds' => implode(' ', array_map(static fn(int|string $phase, mixed $t): string => sprintf('%s %.1f', $phase, Coerce::float($t)), array_keys($seconds), $seconds))],
        );
    }
}
