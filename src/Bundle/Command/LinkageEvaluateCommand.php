<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Evaluate\Confusion;
use Fuzzphony\RecordLinkage\Evaluate\EvaluationReport;
use Fuzzphony\RecordLinkage\Evaluate\Evaluator;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Linker;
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
 * @internal (experimental) The fuzzphony:linkage:evaluate console command: precision, recall and F1 of a link profile on the operator's own
 * labelled pairs, with a threshold sweep and a what-if for other match/review thresholds. An operator tool like fuzzphony:linkage:match:
 * --tenant/--user make it read as that actor. The report names keys and levels, never a value.
 */
#[AsCommand(name: 'fuzzphony:linkage:evaluate', description: '(experimental) Measure precision, recall and F1 of a linkage profile on your own labelled pairs (a CSV of key_a,key_b,label)')]
final class LinkageEvaluateCommand extends Command
{
    use ConsoleVocabulary;

    public function __construct(private readonly Linker $linker)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name')
            ->addArgument('pairs', InputArgument::REQUIRED, 'CSV with the header key_a,key_b,label[,tenant]; label = same|different|1|0|true|false')
            ->addOption('thresholds', null, InputOption::VALUE_REQUIRED, 'Probability thresholds of the sweep, comma-separated', implode(',', Evaluator::DEFAULT_THRESHOLDS))
            ->addOption('what-if', null, InputOption::VALUE_REQUIRED, 'Hypothetical verdict thresholds, e.g. match:0.97,review:0.7')
            ->addOption('errors', null, InputOption::VALUE_REQUIRED, 'List the N worst false positives and false negatives (keys, score, per-field levels)', '0')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the report)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Read as this tenant (a tenant-scoped index needs it)')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Read as this user');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        foreach (['tenant', 'user'] as $option) {
            if ($input->getOption($option) === '') {
                $io->error(sprintf('--%s needs a value.', $option));

                return Command::FAILURE;
            }
        }
        try {
            $thresholds = Evaluator::parseThresholds(Coerce::str($input->getOption('thresholds')));
            $whatIf = self::whatIf($input->getOption('what-if'));
            $errors = $input->getOption('errors');
            if (!is_string($errors) || preg_match('/^\d{1,3}$/', $errors) !== 1) {
                throw new InvalidQuery('--errors takes a number from 0 to ' . Evaluator::MAX_ERRORS . '.');
            }
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->viaCommand('linkage:evaluate')->unlogged();
            $tenant = $input->getOption('tenant');
            $user = $input->getOption('user');
            if (is_string($tenant) || is_string($user)) {
                $query = $query->asActor(new Actor(is_string($tenant) ? $tenant : null, is_string($user) ? $user : null));
            }
            $report = $query->evaluate(Coerce::str($input->getArgument('pairs')), $thresholds, $whatIf, (int) $errors);
        } catch (InvalidQuery|InvalidDefinition|LinkageNotTrained|SearchRefused $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($report, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        $this->print($io, $report);

        return Command::SUCCESS;
    }

    /** @return array{match?: float, review?: float}|null */
    private static function whatIf(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $out = [];
        foreach (explode(',', Coerce::str($value)) as $part) {
            [$name, $number] = array_pad(explode(':', trim($part), 2), 2, '');
            if (!in_array($name, ['match', 'review'], true) || !is_numeric($number) || isset($out[$name])) {
                throw new InvalidQuery('--what-if takes match:<0..1> and/or review:<0..1>, e.g. --what-if=match:0.97,review:0.7.');
            }
            $out[$name] = (float) $number;
        }

        return $out;
    }

    private function print(SymfonyStyle $io, EvaluationReport $report): void
    {
        $c = $report->counts;
        $s = $c['skipped'];
        $io->writeln(sprintf('<info>Profile %s</info>, weights v%d, %.1f ms', OutputFormatter::escape($report->profile), $report->weightsVersion, $report->tookMs));
        $io->writeln(sprintf(
            '%d line(s): %d labelled same, %d labelled different; %d scored (%d same, %d different)',
            $c['lines'],
            $c['labelled_same'],
            $c['labelled_different'],
            $c['scored'],
            $c['scored_same'],
            $c['scored_different'],
        ));
        $io->writeln(sprintf('Skipped: %d malformed, %d same key twice, %d with a row that is missing or not visible, %d of another tenant', $s['malformed'], $s['same_key'], $s['unavailable'], $s['tenant_mismatch']));
        if ($report->malformedLines !== []) {
            $io->writeln(sprintf('<comment>Malformed line(s): %s%s</comment>', implode(', ', $report->malformedLines), $s['malformed'] > count($report->malformedLines) ? ', ...' : ''));
        }
        $at = $report->current;
        $io->section(sprintf('At the profile thresholds (match %s, review %s)', $report->thresholds['match'], $report->thresholds['review']));
        $io->table(self::HEADER, [self::row('match', $at['match']), self::row('review', $at['review'])]);
        $io->writeln(sprintf('Review band: %d pair(s), %d of them truly the same', $at['band']['size'], $at['band']['same']));
        if ($report->whatIf !== null && $report->whatIfThresholds !== null) {
            $io->section(sprintf('What if (match %s, review %s)', $report->whatIfThresholds['match'], $report->whatIfThresholds['review']));
            $io->table(self::HEADER, [self::row('match', $report->whatIf['match']), self::row('review', $report->whatIf['review'])]);
            $io->writeln(sprintf('Review band: %d pair(s), %d of them truly the same', $report->whatIf['band']['size'], $report->whatIf['band']['same']));
        }
        $io->section('Threshold sweep');
        $io->table(self::HEADER, array_map(fn(Confusion $row): array => self::row((string) $row->threshold, $row->toArray()), $report->sweep));
        $io->writeln($report->bestThreshold === null ? 'Best F1: undefined (no threshold has both a precision and a recall)' : sprintf('Best F1 at the threshold %s', $report->bestThreshold));
        foreach (['False positives (labelled different, scored high)' => $report->falsePositives, 'False negatives (labelled same, scored low)' => $report->falseNegatives] as $title => $errors) {
            if ($errors === []) {
                continue;
            }
            $io->section($title);
            foreach ($errors as $error) {
                $io->writeln(sprintf('%s  %s  P=%.4f  %.2f bits  similarity %.2f', OutputFormatter::escape($error['a']), OutputFormatter::escape($error['b']), $error['probability'], $error['bits'], $error['similarity']));
                $io->writeln('    ' . implode('; ', array_map(static fn(array $f): string => sprintf('%s %s %+.2f', $f['name'], $f['level'], $f['bits']), $error['fields'])));
            }
        }
    }

    private const array HEADER = ['threshold', 'TP', 'FP', 'FN', 'TN', 'precision', 'recall', 'F1'];

    /**
     * @param array<string, mixed> $c
     *
     * @return list<string>
     */
    private static function row(string $label, array $c): array
    {
        $number = static fn(mixed $v): string => is_float($v) ? sprintf('%.4f', $v) : 'n/a';

        return [$label, Coerce::str($c['tp']), Coerce::str($c['fp']), Coerce::str($c['fn']), Coerce::str($c['tn']), $number($c['precision']), $number($c['recall']), $number($c['f1'])];
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys($this->linker->profiles()));
        }
    }
}
