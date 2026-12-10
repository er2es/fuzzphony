<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Support\Coerce;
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
 * @internal (experimental) The fuzzphony:linkage:review console command: the open review pairs of a profile's last completed dedupe run,
 * the most uncertain first, with the per-field explanation (keys and levels only, never a value). An operator tool: it reads as system.
 */
#[AsCommand(name: 'fuzzphony:linkage:review', description: '(experimental) List the open review pairs of the last dedupe run of a linkage profile, with explanations')]
final class LinkageReviewCommand extends Command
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
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Pairs to show (1 to 100)', '20')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'The cursor of the next page (printed under the previous one)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the page)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $limit = $input->getOption('limit');
        if (!is_string($limit) || preg_match('/^[0-9]{1,3}$/', $limit) !== 1) {
            $io->error('--limit must be a number between 1 and 100.');

            return Command::INVALID;
        }
        $after = $input->getOption('after');
        $tenant = $input->getOption('tenant');
        try {
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->asSystem()->unlogged()->viaCommand('fuzzphony:linkage:review');
            $page = (is_string($tenant) ? $query->forTenant($tenant) : $query)->reviewQueue((int) $limit, is_string($after) ? $after : null);
        } catch (InvalidQuery|InvalidConfiguration|SearchRefused $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($page, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        if ($page->pairs === []) {
            $io->success('No open review pair.');

            return Command::SUCCESS;
        }
        foreach ($page->pairs as $pair) {
            $io->section(sprintf(
                '%s ~ %s  %s%s%s',
                OutputFormatter::escape((string) $pair->a),
                OutputFormatter::escape((string) $pair->b),
                $pair->probability === null ? 'not scored' : sprintf('P=%.4f', $pair->probability),
                $pair->guardCut ? '  guard cut' : '',
                $pair->previous === null ? '' : sprintf('  previous decision: %s (a row changed since)', $pair->previous->label()),
            ));
            $io->table(['field', 'level', 'bits', 'm', 'u'], array_map(static fn(FieldComparison $f): array => [$f->name, $f->level, sprintf('%+.2f', $f->weight), sprintf('%.4g', $f->m), sprintf('%.4g', $f->u)], $pair->fields));
        }
        if ($page->next !== null) {
            $io->writeln(sprintf('Next page: --after=%s', $page->next));
        }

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
