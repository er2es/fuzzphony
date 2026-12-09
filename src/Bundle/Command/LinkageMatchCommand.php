<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Exception\InvalidQuery;
use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Search\Actor;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Exception\LinkageNotTrained;
use Fuzzphony\RecordLinkage\Linker;
use Fuzzphony\RecordLinkage\LinkResult;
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
 * @internal (experimental) The fuzzphony:linkage:match console command: one lookup with its candidates and per-field explanation. An
 * operator tool like fuzzphony:search: it runs no guard and asks no voter; --tenant/--user only make it look up as that actor.
 */
#[AsCommand(name: 'fuzzphony:linkage:match', description: '(experimental) Look a person or company up with a linkage profile and see why each candidate matches')]
final class LinkageMatchCommand extends Command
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
            ->addOption('set', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A probe value as key=value, e.g. -s name="Kovács János" -s birth_date=1975-03-12')
            ->addOption('probe', null, InputOption::VALUE_REQUIRED, 'The probe as a JSON object, e.g. --probe=\'{"name": "Kovács János"}\' (-s values win)')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Candidates to show', '10')
            ->addOption('include-review', 'a', InputOption::VALUE_NONE, 'Also show the candidates below the review threshold')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Alias of --include-review')
            ->addOption('match', null, InputOption::VALUE_REQUIRED, 'Match threshold for this run (0..1)')
            ->addOption('review', null, InputOption::VALUE_REQUIRED, 'Review threshold for this run (0..1)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the result)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json')
            ->addOption('log', null, InputOption::VALUE_NONE, 'Write the lookup to the search log (off by default, as for fuzzphony:search)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Look up as this tenant (a tenant-scoped index needs it)')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Look up as this user (carried for the search log)');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        foreach (['tenant', 'user'] as $option) {
            if ($input->getOption($option) === '') {
                $io->error(sprintf('--%s needs a value.', $option));

                return Command::INVALID;
            }
        }
        $probe = $this->probe($input, $io);
        if ($probe === null) {
            return Command::INVALID;
        }
        try {
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->limit(Coerce::int($input->getOption('limit')));
            $tenant = $input->getOption('tenant');
            $user = $input->getOption('user');
            if (is_string($tenant) || is_string($user)) {
                $query = $query->asActor(new Actor(is_string($tenant) ? $tenant : null, is_string($user) ? $user : null));
            }
            $match = $input->getOption('match');
            $review = $input->getOption('review');
            foreach (compact('match', 'review') as $option => $value) {
                if ($value !== null && !is_numeric($value)) {
                    $io->error(sprintf('--%s must be a number between 0 and 1.', $option));

                    return Command::INVALID;
                }
            }
            if ($match !== null || $review !== null) {
                $query = $query->thresholds(is_numeric($match) ? (float) $match : null, is_numeric($review) ? (float) $review : null);
            }
            $query = ($input->getOption('include-review') === true || $input->getOption('all') === true) ? $query->includeNonMatches() : $query;
            $result = ($input->getOption('log') === true ? $query : $query->unlogged())->match($probe);
        } catch (InvalidQuery|InvalidDefinition|LinkageNotTrained|SearchRefused $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($result, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        $this->print($io, $result);

        return Command::SUCCESS;
    }

    /** @return array<string, string>|null the probe from --probe and -s (a message names the option, never a value) */
    private function probe(InputInterface $input, SymfonyStyle $io): ?array
    {
        $probe = [];
        $json = $input->getOption('probe');
        if (is_string($json)) {
            try {
                $decoded = json_decode($json, true, 4, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $decoded = null;
            }
            if (!is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
                $io->error('--probe must be a JSON object of key: value.');

                return null;
            }
            foreach ($decoded as $key => $value) {
                if (!is_string($value) && $value !== null) {
                    $io->error(sprintf('--probe: the value of "%s" must be a string.', $key));

                    return null;
                }
                $probe[(string) $key] = (string) $value;
            }
        }
        foreach (array_map(Coerce::str(...), (array) $input->getOption('set')) as $set) {
            $at = strpos($set, '=');
            if ($at === false || $at === 0) {
                $io->error('-s takes key=value, e.g. -s name="Kovács János".');

                return null;
            }
            $probe[substr($set, 0, $at)] = substr($set, $at + 1);
        }
        if ($probe === []) {
            $io->error('Give the probe with -s key=value (or --probe=\'{...}\').');

            return null;
        }

        return $probe;
    }

    private function print(SymfonyStyle $io, LinkResult $result): void
    {
        $io->writeln(sprintf(
            '<info>%d candidate(s)</info> of %d scored, %d at match or review, weights v%d, %.1f ms',
            count($result->candidates),
            $result->candidatesScored,
            $result->matched,
            $result->weightsVersion,
            $result->tookMs,
        ));
        foreach ($result->ignored as $key => $why) {
            $io->writeln(sprintf('<comment>Not used: %s (%s)</comment>', OutputFormatter::escape($key), $why));
        }
        if ($result->capped !== []) {
            $io->writeln(sprintf('<comment>Capped passes (their best candidates were kept): %s</comment>', implode(', ', $result->capped)));
        }
        foreach ($result->candidates as $rank => $candidate) {
            $io->section(sprintf('#%d %s %s  %.0f %% (%d/%d fields)  P=%.4f  %s  W=%.2f bits  (passes: %s)', $rank + 1, OutputFormatter::escape($candidate->kind), OutputFormatter::escape((string) $candidate->id), round($candidate->similarity * 100), $candidate->comparedFields, $candidate->probedFields, $candidate->probability, $candidate->verdict->value, $candidate->weight, implode(', ', $candidate->passes)));
            $rows = [];
            foreach ($candidate->fields as $field) {
                $rows[] = [$field->name, $field->level, sprintf('%+.2f', $field->weight), sprintf('%.4g', $field->m), sprintf('%.4g', $field->u), $field->similarity === null ? '' : sprintf('%.2f', $field->similarity), $field->note ?? ''];
            }
            $io->table(['field', 'level', 'bits', 'm', 'u', 'similarity', 'note'], $rows);
        }
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('profile')) {
            $suggestions->suggestValues(array_keys($this->linker->profiles()));
        }
    }
}
