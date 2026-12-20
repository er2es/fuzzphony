<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Training\TrainingResult;
use Fuzzphony\RecordLinkage\Training\TrainOptions;
use Fuzzphony\RecordLinkage\Weights\Freshness;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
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
 * @internal (experimental) The fuzzphony:linkage:train console command: trains a profile (per tenant on a tenant-scoped index) as
 * system with the admin connection, prints the m/u table and how the training went, and stores and activates a new weights version.
 */
#[AsCommand(name: 'fuzzphony:linkage:train', description: '(experimental) Train the weights of a linkage profile from the index itself (no labels) and activate them')]
final class LinkageTrainCommand extends Command
{
    public function __construct(
        private readonly Trainer $trainer,
        private readonly WeightsStore $store,
        private readonly ProfileRegistry $profiles,
        private readonly ?Freshness $freshness = null,
        /** the configured base options (`fuzzphony.linkage.training`): frequent values on/off and their floor */
        private readonly TrainOptions $base = new TrainOptions(),
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $defaults = new TrainOptions();
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Train this tenant (a tenant-scoped index trains per tenant, from its rows only)')
            ->addOption('all-tenants', null, InputOption::VALUE_NONE, 'Train every tenant with rows, one after the other')
            ->addOption('sample', null, InputOption::VALUE_REQUIRED, 'Rows whose blocking candidates feed EM', (string) $defaults->sample)
            ->addOption('random-pairs', null, InputOption::VALUE_REQUIRED, 'Random pairs that estimate u', (string) $defaults->randomPairs)
            ->addOption('max-iterations', null, InputOption::VALUE_REQUIRED, 'EM iterations at most', (string) $defaults->maxIterations)
            ->addOption('seed', null, InputOption::VALUE_REQUIRED, 'Sampling seed (the same data and seed give the same weights)', (string) $defaults->seed)
            ->addOption('min-rows', null, InputOption::VALUE_REQUIRED, 'Refuse a profile or tenant with fewer rows', (string) $defaults->minRows)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Train and print, store nothing')
            ->addOption('if-stale', null, InputOption::VALUE_NONE, 'Train only when the doctor would ask for it (rows without weights, the profile changed, the row count drifted over 25 %); otherwise say so and exit 0')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Activate the new version even when EM did not converge')
            ->setHelp(<<<'HELP'
                Trains from the index itself: u from random pairs, m and lambda by EM on the blocking candidates of a seeded sample. The
                time depends on the sample sizes, not on the table. A new version is stored and activated in one transaction; roll back
                with <info>fuzzphony:linkage:weights <profile> --activate=<version></info>. A run that did not converge is stored but not
                activated (exit code 1) unless <info>--force</info> is given.
                <info>--if-stale</info> (for a deploy step or cron; the worker retrains by itself) trains only when a new training is due.
                HELP);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profile = Coerce::str($input->getArgument('profile'));
        $tenant = $input->getOption('tenant');
        $all = $input->getOption('all-tenants') === true;
        if ($all && is_string($tenant)) {
            $io->error('Give --tenant or --all-tenants, not both.');

            return Command::INVALID;
        }
        try {
            $options = new TrainOptions(
                sample: self::number($input, 'sample'),
                randomPairs: self::number($input, 'random-pairs'),
                maxIterations: self::number($input, 'max-iterations'),
                seed: self::number($input, 'seed'),
                minRows: self::number($input, 'min-rows'),
                frequencyFloor: $this->base->frequencyFloor,
                frequentValues: $this->base->frequentValues,
            );
            $tenants = $all ? $this->trainer->tenants($profile) : [is_string($tenant) ? $tenant : null];
            if ($tenants === []) {
                $io->warning(sprintf('The index of profile "%s" has no rows with a tenant: nothing to train.', $profile));

                return Command::SUCCESS;
            }
            $failed = 0;
            foreach ($tenants as $each) {
                $failed += $this->trainOne($io, $profile, $each, $options, $input->getOption('dry-run') === true, $all, $input->getOption('force') === true, $input->getOption('if-stale') === true) ? 0 : 1;
            }
        } catch (FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** With --all-tenants a tenant that cannot be trained is reported and the others go on. */
    private function trainOne(SymfonyStyle $io, string $profile, int|string|null $tenant, TrainOptions $options, bool $dryRun, bool $all, bool $force, bool $ifStale): bool
    {
        $key = $this->trainer->tenantKey($profile, $tenant);
        if ($tenant !== null) {
            $io->section(sprintf('Tenant %s', (string) $tenant));
        }
        if ($ifStale && $this->freshness !== null) {
            $reason = $this->freshness->reason($profile, $key, $this->store);
            if ($reason === null) {
                $io->writeln(sprintf('Linkage profile "%s"%s is fresh (the active weights fit the profile, the row count is within 25 %% of the training): no training needed.', $profile, $tenant === null ? '' : ' for this tenant'));

                return true;
            }
            $io->writeln(sprintf('Training is due: %s.', $reason));
        }
        try {
            $started = hrtime(true);
            $result = $this->store->exclusively($profile, $key, fn(): TrainingResult => $this->trainer->train($profile, $tenant, $options));
        } catch (FuzzphonyException $e) {
            if (!$all) {
                throw $e;
            }
            $io->error($e->getMessage());

            return false;
        }
        $this->print($io, $result, (hrtime(true) - $started) / 1e9);
        if ($dryRun) {
            $io->note('Dry run: nothing was stored.');

            return true;
        }
        $converged = $result->stats['converged'] === true;
        $version = $this->store->save($result, $converged || $force);
        if (!$converged && !$force) {
            $io->error(sprintf(
                'Stored version %d of profile "%s" but did NOT activate it: EM did not converge (the active version is unchanged). Train again with more --max-iterations, or activate it anyway with fuzzphony:linkage:weights %s --activate=%d --force%s.',
                $version,
                $profile,
                $profile,
                $version,
                $tenant === null ? '' : ' --tenant=' . $tenant,
            ));

            return false;
        }
        $io->success(sprintf('Stored and activated version %d of profile "%s"%s.', $version, $profile, $converged ? '' : ' (--force: EM did not converge)'));

        return true;
    }

    private function print(SymfonyStyle $io, TrainingResult $result, float $seconds): void
    {
        $stats = $result->stats;
        $io->writeln(sprintf(
            ' %d rows, sample %s, %s random pairs, %s candidate pairs, lambda %.4f, %.1f s',
            $result->rows,
            Coerce::str($stats['sample']),
            Coerce::str($stats['random_pairs']),
            Coerce::str($stats['union_pairs']),
            $result->model->lambda,
            $seconds,
        ));
        LinkageWeightsCommand::table($io, $result->model);
        $passes = [];
        foreach (is_array($stats['passes']) ? $stats['passes'] : [] as $label => $pass) {
            $pass = is_array($pass) ? $pass : [];
            $passes[] = [(string) $label, Coerce::str($pass['pairs'] ?? 0), Coerce::str($pass['iterations'] ?? 0), ($pass['converged'] ?? false) === true ? 'yes' : 'no', sprintf('%.4f', Coerce::float($pass['lambda'] ?? 0))];
        }
        $io->table(['Pass', 'Pairs', 'Iterations', 'Converged', 'Lambda'], $passes);
        foreach (is_array($stats['fallbacks']) ? $stats['fallbacks'] : [] as $field => $why) {
            $io->warning(sprintf('"%s": %s', (string) $field, Coerce::str($why)));
        }
        foreach ($stats['warnings'] as $warning) {
            // the warning's text is the Trainer's (tested there); a lambda above the limit is not reachable with the command's samples
            $io->warning($warning); // @codeCoverageIgnore
        }
        if ($stats['converged'] !== true) {
            $io->warning('EM did not converge within --max-iterations.');
        }
    }

    private static function number(InputInterface $input, string $option): int
    {
        $value = $input->getOption($option);
        if (!is_string($value) || preg_match('/^\d+$/', $value) !== 1) {
            throw new InvalidConfiguration(sprintf('--%s takes a whole number.', $option));
        }

        return (int) $value;
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys($this->profiles->all()));
        }
    }
}
