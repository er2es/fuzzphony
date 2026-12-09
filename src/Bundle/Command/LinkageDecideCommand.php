<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\Review\ReviewDecision;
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
 * @internal (experimental) The fuzzphony:linkage:decide console command: stores (or with --undo removes) a human decision on two rows,
 * applied by the next dedupe run. Runs as system: the decision and its audit row name `system:fuzzphony:linkage:decide` via `command`.
 */
#[AsCommand(name: self::NAME, description: '(experimental) Decide that two rows are the same entity or different ones (applied by the next dedupe run)')]
final class LinkageDecideCommand extends Command
{
    use ConsoleVocabulary;

    public const string NAME = 'fuzzphony:linkage:decide';

    public function __construct(private readonly Linker $linker)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addArgument('a', InputArgument::REQUIRED, 'The key of one row (a composite key encoded)')
            ->addArgument('b', InputArgument::REQUIRED, 'The key of the other row')
            ->addArgument('decision', InputArgument::OPTIONAL, 'same or different (not with --undo)')
            ->addOption('undo', null, InputOption::VALUE_NONE, 'Remove the decision on the two rows')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Why (at most 500 characters, no personal data; never copied to the audit log)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the outcome)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = self::wantsJson($input, $output); // validated before anything is changed
        $io = new SymfonyStyle($input, $output);
        $undo = $input->getOption('undo') === true;
        $label = $input->getArgument('decision');
        $decision = is_string($label) ? ReviewDecision::fromLabel($label) : null;
        if ($undo === is_string($label) || (!$undo && $decision === null)) {
            $io->error('Give same or different, or --undo (not both).');

            return Command::INVALID;
        }
        $tenant = $input->getOption('tenant');
        $note = $input->getOption('note');
        try {
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->asSystem()->unlogged()->viaCommand(self::NAME);
            $query = is_string($tenant) ? $query->forTenant($tenant) : $query;
            $a = Coerce::str($input->getArgument('a'));
            $b = Coerce::str($input->getArgument('b'));
            $outcome = $decision === null ? $query->undo($a, $b) : $query->decide($a, $b, $decision, is_string($note) ? $note : null);
        } catch (InvalidQuery|InvalidConfiguration|SearchRefused $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($json) {
            $output->writeln(json_encode($outcome, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        $pair = sprintf('%s ~ %s', OutputFormatter::escape((string) $outcome->a), OutputFormatter::escape((string) $outcome->b));
        if (!$outcome->changed) {
            $io->success(sprintf('%s: nothing to change (%s).', $pair, $outcome->decision?->label() ?? 'no decision'));

            return Command::SUCCESS;
        }
        $io->success($outcome->decision === null
            ? sprintf('%s: the "%s" decision is removed; the next dedupe run applies it.', $pair, $outcome->previous?->label() ?? '')
            : sprintf('%s: decided %s%s; the next dedupe run applies it.', $pair, $outcome->decision->label(), $outcome->previous === null ? '' : sprintf(' (was %s)', $outcome->previous->label())));
        if ($outcome->explanation !== null) {
            $io->warning(sprintf("Conflict: %s\n%s", $outcome->explanation, implode(', ', array_map(static fn(array $p): string => sprintf('%s ~ %s', $p[0], $p[1]), $outcome->conflicts))));
        }

        return Command::SUCCESS;
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys(array_filter($this->linker->profiles(), static fn(ProfileDefinition $p): bool => $p->dedupe !== null)));
        }
        if ($input->mustSuggestArgumentValuesFor('decision')) {
            $suggestions->suggestValues(['same', 'different']);
        }
    }
}
