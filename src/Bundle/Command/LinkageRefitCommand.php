<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Active\ActiveTuning;
use Fuzzphony\RecordLinkage\Active\Refit;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Training\Trainer;
use Fuzzphony\RecordLinkage\Weights\WeightsStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) The fuzzphony:linkage:refit console command: refits the weights from the human decisions (blended with the active
 * EM weights) and stores the result as an INACTIVE candidate version, with a held-out comparison against the active weights. It never
 * activates anything: that stays fuzzphony:linkage:weights --activate.
 */
#[AsCommand(name: 'fuzzphony:linkage:refit', description: '(experimental) Refit the weights from your decisions into an inactive candidate version, checked on held-out labels')]
final class LinkageRefitCommand extends Command
{
    use ConsoleVocabulary;

    public function __construct(
        private readonly Linker $linker,
        private readonly WeightsStore $store,
        private readonly Trainer $trainer,
        private readonly ProfileRegistry $profiles,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->setHelp(<<<'TXT'
                Learns from the decisions (same / different) a reviewer made: per field and level, m comes from the "same" labels and u from the
                "different" ones, blended with the active weights as <info>--prior-weight</info> pseudo-counts. A third of the labels (<info>--holdout</info>)
                is held back: the candidate is stored only if it is not worse than the active weights on them. Too few labels (<info>--min-per-class</info>
                of each class) refuse. The candidate is stored but NOT activated; compare, then run
                <info>fuzzphony:linkage:weights <profile> --activate=<version></info>.
                TXT)
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addOption('prior-weight', null, InputOption::VALUE_REQUIRED, 'Pseudo-counts of the active weights in every m and u', (string) Refit::PRIOR_WEIGHT)
            ->addOption('min-per-class', null, InputOption::VALUE_REQUIRED, 'Same and different labels needed', (string) Refit::MIN_PER_CLASS)
            ->addOption('holdout', null, InputOption::VALUE_REQUIRED, 'Share of the labels held back for the check (0.05 to 0.5)', (string) Refit::HOLDOUT)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do the check, store nothing')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the report)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profile = Coerce::str($input->getArgument('profile'));
        $tenant = $input->getOption('tenant');
        $prior = $input->getOption('prior-weight');
        $min = $input->getOption('min-per-class');
        $holdout = $input->getOption('holdout');
        if (!is_string($prior) || preg_match('/^[0-9]{1,5}$/', $prior) !== 1 || (int) $prior < 1 || !is_string($min) || preg_match('/^[0-9]{1,6}$/', $min) !== 1 || (int) $min < 1) {
            $io->error('--prior-weight and --min-per-class take a number of at least 1.');

            return Command::INVALID;
        }
        if (!is_string($holdout) || !is_numeric($holdout) || (float) $holdout < 0.05 || (float) $holdout > 0.5) {
            $io->error('--holdout takes a number from 0.05 to 0.5.');

            return Command::INVALID;
        }
        try {
            $query = $this->linker->profile($profile)->asSystem()->unlogged()->viaCommand('fuzzphony:linkage:refit');
            $labels = (is_string($tenant) ? $query->forTenant($tenant) : $query)->labels();
            $key = $this->trainer->tenantKey($profile, is_string($tenant) ? $tenant : null);
            $report = (new ActiveTuning($this->store, $this->profiles))->refit($profile, $key, $labels, (int) $prior, (int) $min, (float) $holdout, $input->getOption('dry-run') === true);
        } catch (FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($report, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        } else {
            $l = self::arr($report['labels']);
            $io->writeln(sprintf('<info>Profile %s</info>, active weights v%d: %d same, %d different labels used (%d stale)', OutputFormatter::escape($profile), Coerce::int($report['base_version']), Coerce::int($l['same']), Coerce::int($l['different']), Coerce::int($l['stale'])));
            if (is_array($report['holdout'])) {
                $h = $report['holdout'];
                foreach (['active' => 'Active weights', 'candidate' => 'Candidate'] as $which => $title) {
                    $e = self::arr($h[$which]);
                    $m = self::arr($e['match']);
                    $r = self::arr($e['review']);
                    $io->writeln(sprintf('  %-15s on %d held-out labels: log-loss %s; match: precision %s recall %s; review: precision %s recall %s', $title, Coerce::int($e['n']), self::num($e['log_loss']), self::num($m['precision']), self::num($m['recall']), self::num($r['precision']), self::num($r['recall'])));
                }
            }
            if ($report['stored'] !== null) {
                $io->success(sprintf('Stored candidate version %d (NOT active). Compare it, then: fuzzphony:linkage:weights %s --activate=%d', Coerce::int($report['stored']), $profile, Coerce::int($report['stored'])));
            } else {
                $io->warning('Nothing stored: ' . Coerce::str($report['reason']));
            }
        }

        return $report['stored'] !== null || $input->getOption('dry-run') === true ? Command::SUCCESS : Command::FAILURE;
    }

    /** @return array<array-key, mixed> */
    private static function arr(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }

    private static function num(mixed $v): string
    {
        return is_float($v) ? sprintf('%.4f', $v) : 'n/a';
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys(array_filter($this->linker->profiles(), static fn(ProfileDefinition $p): bool => $p->dedupe !== null)));
        }
    }
}
