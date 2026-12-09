<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Incremental\IncrementalRun;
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
 * @internal (experimental) The fuzzphony:linkage:incremental console command: runs the incremental cycles of a profile (per tenant on a tenant-scoped
 * index) until nothing is left to do, optionally replaying from a point in time. The worker does the same continuously; this is the manual and the
 * replay path. Prints counts only, never a key or a value.
 */
#[AsCommand(name: 'fuzzphony:linkage:incremental', description: '(experimental) Bring the clusters of a linkage profile up to date with the changed rows (incremental, replay)')]
final class LinkageIncrementalCommand extends Command
{
    public function __construct(
        private readonly IncrementalRun $incremental,
        private readonly ProfileRegistry $profiles,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe.incremental: true)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Only this tenant (default on a tenant-scoped index: every tenant)')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Replay: move the watermark back to this time (any date/time PHP parses, e.g. "2026-12-01 08:00") and process what changed after it')
            ->addOption('force', null, InputOption::VALUE_NONE, 'With --since: process the rows indexed after it again even when their compared values did not change')
            ->addOption('slice', null, InputOption::VALUE_REQUIRED, 'Seconds one cycle may take (default: the profile\'s dedupe.incremental.slice)')
            ->setHelp(<<<'HELP'
                Reads the rows of the profile's index whose compared values changed since the last cycle (new, changed, deleted) and updates their pairs,
                clusters and review entries with the same scorer, weights, guard and decisions as the batch run. Idempotent: running it twice, or
                after a crash, gives the same state.

                  <info>bin/console fuzzphony:linkage:incremental person</info>
                  <info>bin/console fuzzphony:linkage:incremental person --since="2026-12-01 08:00"</info>

                A tenant whose backlog is above dedupe.incremental.max_backlog is left alone: run <info>fuzzphony:linkage:dedupe</info> (above that size a batch is cheaper).
                HELP);
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues($this->incremental->profiles());
        }
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profile = Coerce::str($input->getArgument('profile'));
        $slice = $input->getOption('slice');
        if ($slice !== null && (!is_string($slice) || !is_numeric($slice) || (float) $slice <= 0)) {
            $io->error('--slice takes a positive number of seconds.');

            return Command::INVALID;
        }
        $since = null;
        if (is_string($input->getOption('since'))) {
            try {
                $since = new \DateTimeImmutable($input->getOption('since'));
            } catch (\Exception) {
                $io->error('--since is not a date or time PHP can read.');

                return Command::INVALID;
            }
        }
        $tenant = $input->getOption('tenant');
        try {
            $this->profiles->get($profile);
            $tenants = is_string($tenant) ? [$tenant] : $this->incremental->tenants($profile);
            $failed = false;
            foreach ($tenants === [] ? [null] : $tenants as $each) {
                if ($since !== null || $input->getOption('force') === true) {
                    $marked = $this->incremental->reset($profile, $each, $since, $input->getOption('force') === true);
                    if ($marked > 0) {
                        $io->writeln(sprintf('%d row(s) marked to be processed again.', $marked));
                    }
                }
                $total = [];
                $result = null;
                for ($i = 0; $i < 10_000; ++$i) {
                    $result = $this->incremental->cycle($profile, $each, $slice === null ? null : (float) $slice);
                    foreach ($result->counts as $outcome => $n) {
                        $total[$outcome] = ($total[$outcome] ?? 0) + $n;
                    }
                    $failed = $failed || $result->failures > 0;
                    if ($result->parked !== null || $result->failures > 0 || ($result->changed() === 0 && !$result->busy)) {
                        break;
                    }
                }
                $label = sprintf('Linkage "%s"%s', $profile, $each === null ? '' : ' tenant ' . $each);
                if ($result?->parked !== null) {
                    $io->warning(sprintf('%s is parked: %s.%s', $label, $result->parked, $result->parked === 'backlog' ? sprintf(' %d changes wait; run bin/console fuzzphony:linkage:dedupe %s (a batch is cheaper above max_backlog).', $result->backlog, $profile) : ''));
                    $failed = true;
                    continue;
                }
                $io->writeln(sprintf('%s: %s', $label, $total === [] ? 'up to date' : implode(', ', array_map(static fn(string $k, int $v): string => $v . ' ' . $k, array_keys($total), $total))));
                if ($result !== null && $result->failures > 0) {
                    $io->error(sprintf('%d event(s) failed: %s', $result->failures, implode(', ', array_keys($result->failureClasses))));
                }
            }
        } catch (FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
