<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Active\NextLabels;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Scoring\FieldComparison;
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
 * @internal (experimental) The fuzzphony:linkage:next-labels console command (active learning): the pairs a human label would teach the most,
 * near the match or review threshold and spread over different comparator-level patterns; never a pair that already has a decision. Prints
 * keys and levels, never a value. Label them with fuzzphony:linkage:decide (or the review UI).
 */
#[AsCommand(name: 'fuzzphony:linkage:next-labels', description: '(experimental) The next pairs worth labelling: uncertain and different from each other (active learning)')]
final class LinkageNextLabelsCommand extends Command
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
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Pairs to show (1 to ' . NextLabels::MAX_LIMIT . ')', '10')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the pairs)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $limit = $input->getOption('limit');
        if (!is_string($limit) || preg_match('/^[0-9]{1,3}$/', $limit) !== 1) {
            $io->error('--limit must be a number between 1 and ' . NextLabels::MAX_LIMIT . '.');

            return Command::INVALID;
        }
        $tenant = $input->getOption('tenant');
        try {
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->asSystem()->unlogged()->viaCommand('fuzzphony:linkage:next-labels');
            $labels = (is_string($tenant) ? $query->forTenant($tenant) : $query)->nextLabels((int) $limit);
        } catch (InvalidQuery|InvalidConfiguration|SearchRefused $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($labels, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        if ($labels === []) {
            $io->success('No undecided pair to label (run fuzzphony:linkage:dedupe first, or everything is decided).');

            return Command::SUCCESS;
        }
        foreach ($labels as $label) {
            $io->section(sprintf('%s ~ %s  P=%.4f  (%s)', OutputFormatter::escape((string) $label->a), OutputFormatter::escape((string) $label->b), $label->probability, $label->reason));
            $io->writeln('    ' . implode('; ', array_map(static fn(FieldComparison $f): string => sprintf('%s %s %+.2f', $f->name, $f->level, $f->weight), $label->fields)));
        }
        $io->writeln(sprintf('Decide them with: bin/console fuzzphony:linkage:decide %s <key_a> <key_b> same|different', OutputFormatter::escape(Coerce::str($input->getArgument('profile')))));

        return Command::SUCCESS;
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys(array_filter($this->linker->profiles(), static fn(ProfileDefinition $p): bool => $p->dedupe !== null)));
        }
    }
}
