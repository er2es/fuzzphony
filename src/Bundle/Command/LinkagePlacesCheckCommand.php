<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Exception\InvalidDefinition;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Locale\GazetteerLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal (experimental) The fuzzphony:linkage:places:check console command: validates a place gazetteer file offline; nothing touches the database. */
#[AsCommand(name: 'fuzzphony:linkage:places:check', description: '(experimental) Validate a place gazetteer file (<locale>.places.csv): rows, ambiguous names, orphan parents, cycles')]
final class LinkagePlacesCheckCommand extends Command
{
    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'The gazetteer file (CSV: id,name,kind,parent,valid_to)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = Coerce::str($input->getArgument('file'));
        $json = Coerce::str($input->getOption('format')) === 'json';
        if (!is_file($file)) {
            $json ? $output->writeln(json_encode(['error' => sprintf('"%s" is not a file.', $file), 'violations' => []], JSON_THROW_ON_ERROR)) : $io->error(sprintf('"%s" is not a file.', $file));

            return Command::FAILURE;
        }
        try {
            $gazetteer = GazetteerLoader::read($file);
        } catch (FuzzphonyException $e) {
            $violations = $e instanceof InvalidDefinition ? array_values($e->violations) : [];
            $json ? $output->writeln(json_encode(['error' => $e->getMessage(), 'violations' => $violations], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) : $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($json) {
            $output->writeln(json_encode(['rows' => $gazetteer->rows, 'names' => $gazetteer->names(), 'fingerprint' => $gazetteer->fingerprint(), 'warnings' => $gazetteer->warnings], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return Command::SUCCESS;
        }
        $io->writeln(sprintf('%d row(s), %d usable name(s), fingerprint %s.', $gazetteer->rows, $gazetteer->names(), $gazetteer->fingerprint()));
        foreach ($gazetteer->warnings as $warning) {
            $io->warning($warning);
        }
        $io->success($gazetteer->warnings === [] ? 'The gazetteer is sound.' : sprintf('The gazetteer loads, with %d warning(s).', count($gazetteer->warnings)));

        return Command::SUCCESS;
    }
}
