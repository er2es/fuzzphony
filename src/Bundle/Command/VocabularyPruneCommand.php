<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Support\Coerce;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal The fuzzphony:vocabulary:prune console command; its CLI is public, the class is not. Prints counts only: the words
 * given with --word are usually what is being erased.
 */
#[AsCommand(name: 'fuzzphony:vocabulary:prune', description: 'Remove the words no indexed document contains from the vocabulary ("did you mean", completion)')]
final class VocabularyPruneCommand extends Command
{
    use ConsoleVocabulary;

    public function __construct(private readonly Fuzzphony $fuzzphony)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('index', InputArgument::OPTIONAL, 'Index name (default: every index with a typo-tolerant field)')
            ->addOption('word', 'w', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only check this word (repeatable; about 1 ms each); default: every word')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the counts)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = self::wantsJson($input, $output, true); // validated before anything is changed
        $io = new SymfonyStyle($input, $output);
        if ($this->fuzzphony->registry()->all() === []) {
            $io->writeln(IndexArgument::NONE);

            return Command::SUCCESS;
        }
        $words = array_values(array_filter(array_map(Coerce::str(...), (array) $input->getOption('word')), static fn(string $w): bool => trim($w) !== ''));
        $results = [];
        foreach (IndexArgument::resolve($this->fuzzphony, $input) as $index) {
            if (!$index->hasFuzzy()) {
                continue;
            }
            try {
                $results[$index->name] = $this->fuzzphony->pruneVocabulary($index->name, $words);
            } catch (FuzzphonyException $e) {
                $io->error(sprintf('%s: %s', $index->name, $e->getMessage()));

                return Command::FAILURE;
            }
        }
        if ($json) {
            $output->writeln(json_encode(['removed' => $results], \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }
        foreach ($results as $name => $removed) {
            $io->writeln(sprintf('%s: %d words removed from the vocabulary.', $name, $removed));
        }
        $io->success('Done.');

        return Command::SUCCESS;
    }
}
