<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Active\ActiveTuning;
use Fuzzphony\RecordLinkage\Active\Advice;
use Fuzzphony\RecordLinkage\Active\Refit;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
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
 * @internal (experimental) The fuzzphony:linkage:advise console command: recommends match and review thresholds from the human decisions,
 * with the measured precision and recall, the sample sizes and the limits of the evidence. It reads; it never changes a threshold or a weight.
 */
#[AsCommand(name: 'fuzzphony:linkage:advise', description: '(experimental) Advise match/review thresholds from your decisions, with the measured trade-off (changes nothing)')]
final class LinkageAdviseCommand extends Command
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
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addOption('target-precision', null, InputOption::VALUE_REQUIRED, 'The precision (Wilson 95 % lower bound) the match threshold must reach', '0.99')
            ->addOption('target-recall', null, InputOption::VALUE_REQUIRED, 'The share of labelled same pairs the review threshold must keep', '0.95')
            ->addOption('min-per-class', null, InputOption::VALUE_REQUIRED, 'Same and different labels needed before any advice', (string) Refit::MIN_PER_CLASS)
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the advice)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profile = Coerce::str($input->getArgument('profile'));
        $tenant = $input->getOption('tenant');
        try {
            $precision = self::fraction($input->getOption('target-precision'), 'target-precision');
            $recall = self::fraction($input->getOption('target-recall'), 'target-recall');
            $min = self::count($input->getOption('min-per-class'), 'min-per-class');
            $query = $this->linker->profile($profile)->asSystem()->unlogged()->viaCommand('fuzzphony:linkage:advise');
            $labels = (is_string($tenant) ? $query->forTenant($tenant) : $query)->labels();
            $key = $this->trainer->tenantKey($profile, is_string($tenant) ? $tenant : null);
            $advice = (new ActiveTuning($this->store, $this->profiles))->advise($profile, $key, $labels, $precision, $recall, $min);
        } catch (InvalidQuery|InvalidConfiguration|SearchRefused|LinkageNotTrained $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } catch (FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($advice, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        $this->print($io, $advice, $profile);

        return Command::SUCCESS;
    }

    private function print(SymfonyStyle $io, Advice $a, string $profile): void
    {
        $l = $a->labels;
        $io->writeln(sprintf('<info>Profile %s</info>: %d same, %d different labels used (%d stale or unusable)', OutputFormatter::escape($profile), $l['same'], $l['different'], $l['unusable']));
        $io->section(sprintf('At the profile thresholds (match %s, review %s)', $a->current['match'], $a->current['review']));
        $io->table(self::HEADER, [self::row('match', $a->atCurrent['match']), self::row('review', $a->atCurrent['review'])]);
        $io->section('Sweep');
        $io->table(self::HEADER, array_map(static fn(array $r): array => self::row(Coerce::str($r['threshold']), $r), $a->sweep));
        if ($a->enough) {
            $io->writeln(sprintf(
                'Advice (target precision %.2f, recall %.2f): match %s, review %s',
                $a->targetPrecision,
                $a->targetRecall,
                $a->recommended['match'] === null ? 'none' : (string) $a->recommended['match'],
                $a->recommended['review'] === null ? 'none' : (string) $a->recommended['review'],
            ));
        }
        foreach ($a->notes as $note) {
            $io->writeln('<comment>' . OutputFormatter::escape($note) . '</comment>');
        }
        $io->writeln('Nothing was changed. Thresholds are set in the profile (thresholds: match, review).');
    }

    private const array HEADER = ['threshold', 'TP', 'FP', 'FN', 'TN', 'precision', 'recall', 'precision 95% CI'];

    /**
     * @param array<string, mixed> $c
     *
     * @return list<string>
     */
    private static function row(string $label, array $c): array
    {
        $number = static fn(mixed $v): string => is_float($v) ? sprintf('%.4f', $v) : 'n/a';
        $ci = is_array($c['precision_ci95'] ?? null) ? sprintf('%.3f-%.3f', Coerce::float($c['precision_ci95'][0]), Coerce::float($c['precision_ci95'][1])) : 'n/a';

        return [$label, Coerce::str($c['tp']), Coerce::str($c['fp']), Coerce::str($c['fn']), Coerce::str($c['tn']), $number($c['precision']), $number($c['recall']), $ci];
    }

    private static function fraction(mixed $value, string $name): float
    {
        if (!is_string($value) || !is_numeric($value) || (float) $value <= 0.0 || (float) $value >= 1.0) {
            throw new InvalidQuery(sprintf('--%s takes a number above 0 and below 1.', $name));
        }

        return (float) $value;
    }

    private static function count(mixed $value, string $name): int
    {
        if (!is_string($value) || preg_match('/^[0-9]{1,6}$/', $value) !== 1 || (int) $value < 1) {
            throw new InvalidQuery(sprintf('--%s takes a number of at least 1.', $name));
        }

        return (int) $value;
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys(array_filter($this->linker->profiles(), static fn(ProfileDefinition $p): bool => $p->dedupe !== null)));
        }
    }
}
