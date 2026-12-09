<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\InvalidConfiguration;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Definition\ProfileDefinition;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\LinkQuery;
use Fuzzphony\RecordLinkage\Review\BulkCriteria;
use Fuzzphony\RecordLinkage\Review\BulkOptions;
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
 * @internal (experimental) The fuzzphony:linkage:decide-where console command: decides (or with --undo reverts) all review pairs the conditions
 * select. A dry run unless --apply (alias --yes). Runs as system: the decisions and their audit rows name `system:fuzzphony:linkage:decide-where` via `bulk-command`.
 */
#[AsCommand(name: self::NAME, description: '(experimental) Decide all review pairs that match a probability bound (and field relations) in one go; dry run unless --yes')]
final class LinkageDecideWhereCommand extends Command
{
    use ConsoleVocabulary;

    public const string NAME = 'fuzzphony:linkage:decide-where';

    public function __construct(private readonly Linker $linker)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addOption('decision', null, InputOption::VALUE_REQUIRED, 'same or different')
            ->addOption('probability', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Probability condition (required, repeatable, ANDed): ">=0.97", "<0.6", "between:0.9,0.99"')
            ->addOption('p', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Alias of --probability')
            ->addOption('field', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Field relation of the two rows (repeatable): tax_id:equal, tax_id:different, tax_id:both-present')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Why (at most 494 characters, no personal data; stored as "bulk: ...")')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('max', null, InputOption::VALUE_REQUIRED, 'The most pairs to decide (more matching pairs are refused)', (string) LinkQuery::BULK_DEFAULT)
            ->addOption('undo', null, InputOption::VALUE_NONE, 'Revert the decisions of the selection (pairs decided as --decision)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Apply (without it: a dry run that changes nothing)')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Alias of --apply')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the outcome)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = self::wantsJson($input, $output); // validated before anything is changed
        $io = new SymfonyStyle($input, $output);
        $label = $input->getOption('decision');
        $decision = is_string($label) ? ReviewDecision::fromLabel($label) : null;
        if ($decision === null) {
            $io->error('Give --decision=same or --decision=different.');

            return Command::INVALID;
        }
        $max = Coerce::str($input->getOption('max'));
        if (preg_match('/^[0-9]{1,9}\z/', $max) !== 1) {
            $io->error('--max is a whole number.');

            return Command::INVALID;
        }
        $tenant = $input->getOption('tenant');
        $note = $input->getOption('note');
        $undo = $input->getOption('undo') === true;
        $apply = $input->getOption('apply') === true || $input->getOption('yes') === true;
        try {
            $criteria = BulkCriteria::parse(array_map(Coerce::str(...), array_values([...(array) $input->getOption('probability'), ...(array) $input->getOption('p')])), array_map(Coerce::str(...), array_values((array) $input->getOption('field'))));
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->asSystem()->unlogged()->viaCommand(self::NAME);
            $query = is_string($tenant) ? $query->forTenant($tenant) : $query;
            $outcome = $query->decideWhere($criteria, $decision, is_string($note) ? $note : null, new BulkOptions((int) $max, $apply, $undo));
        } catch (InvalidQuery|InvalidConfiguration|SearchRefused $e) {
            $io->error(str_replace('<', '\<', $e->getMessage())); // a user's text must not open a style tag; a plain > is harmless

            return Command::FAILURE;
        }
        if ($json) {
            $output->writeln(json_encode($outcome, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        $verb = $undo ? sprintf('have the "%s" decision reverted', $decision->label()) : sprintf('be decided "%s"', $decision->label());
        $range = $outcome->minProbability === null ? '' : sprintf(', probability %.4f to %.4f', $outcome->minProbability, $outcome->maxProbability);
        $sample = implode(', ', array_map(static fn(array $p): string => OutputFormatter::escape(sprintf('%s ~ %s', $p[0], $p[1])), $outcome->sample));
        if ($undo) {
            $verb .= ' (including decisions made by hand)';
        }
        if (!$outcome->applied) {
            $io->success(sprintf('Dry run: %d pair(s) would %s%s. Sample (seeded): %s. Nothing was changed; add --apply to apply.', $outcome->selected, $verb, $range, $sample === '' ? '-' : $sample));

            return Command::SUCCESS;
        }
        $io->success(sprintf('%d pair(s) selected (to %s), %d changed, %d skipped%s; the next dedupe run applies it.', $outcome->selected, $verb, $outcome->changed, $outcome->skipped, $outcome->conflicts > 0 ? sprintf(', %d in conflict with other decisions ("different" wins)', $outcome->conflicts) : ''));

        return Command::SUCCESS;
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys(array_filter($this->linker->profiles(), static fn(ProfileDefinition $p): bool => $p->dedupe !== null)));
        }
        if ($input->mustSuggestOptionValuesFor('decision')) {
            $suggestions->suggestValues(['same', 'different']);
        }
    }
}
