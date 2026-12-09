<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Compare\PlaceComparator;
use Fuzzphony\RecordLinkage\Definition\ProfileRegistry;
use Fuzzphony\RecordLinkage\Locale\PackLoader;
use Fuzzphony\RecordLinkage\Parse\PlaceParser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) The fuzzphony:linkage:places:compare console command: how two place names compare (exact, close, same_region, disagree) without and
 * with the place gazetteer, and the gazetteer id each one has. Offline: the gazetteer files and the locale packs only, nothing touches the database.
 */
#[AsCommand(name: 'fuzzphony:linkage:places:compare', description: '(experimental) Compare two place names without and with the place gazetteer')]
final class LinkagePlacesCompareCommand extends Command
{
    public function __construct(private readonly ?ProfileRegistry $profiles = null)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('a', InputArgument::OPTIONAL, 'The first place')
            ->addArgument('b', InputArgument::OPTIONAL, 'The second place')
            ->addOption('pair', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'More pairs, "A|B" each')
            ->addOption('locale', 'l', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Locale packs to load (default: those of the configured profiles, else hu and en)')
            ->addOption('path', 'p', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Gazetteer directories (default: fuzzphony.linkage.gazetteer_paths)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json', 'table');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pairs = [];
        $a = $input->getArgument('a');
        $b = $input->getArgument('b');
        if (is_string($a) && is_string($b)) {
            $pairs[] = [$a, $b];
        } elseif ($a !== null || $b !== null) {
            $io->error('Give both places, or use --pair="A|B".');

            return Command::FAILURE;
        }
        foreach ((array) $input->getOption('pair') as $pair) {
            $parts = explode('|', Coerce::str($pair), 2);
            if (count($parts) !== 2) {
                $io->error(sprintf('"%s" is not "A|B".', Coerce::str($pair)));

                return Command::FAILURE;
            }
            $pairs[] = [$parts[0], $parts[1]];
        }
        if ($pairs === []) {
            $io->error('Give two places, or --pair="A|B".');

            return Command::FAILURE;
        }
        $locales = array_values(array_map(Coerce::str(...), (array) $input->getOption('locale')));
        if ($locales === []) {
            $locales = $this->profileLocales();
        }
        $paths = array_values(array_map(Coerce::str(...), (array) $input->getOption('path')));
        if ($paths === []) {
            $paths = $this->profiles?->gazetteerPaths() ?? [];
        }
        try {
            $with = PackLoader::load($locales, $this->profiles?->localePaths() ?? [], $paths);
            $without = PackLoader::load($locales, $this->profiles?->localePaths() ?? []);
        } catch (FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $on = new PlaceComparator($with);
        $off = new PlaceComparator($without);
        $parser = new PlaceParser($with);
        $rows = [];
        foreach ($pairs as [$x, $y]) {
            $withResult = $on->compare($x, $y);
            $withoutResult = $off->compare($x, $y);
            $idX = $parser->id($x);
            $idY = $parser->id($y);
            $rows[] = [
                'a' => $x, 'b' => $y,
                'without' => ['level' => $withoutResult->level, 'similarity' => round($withoutResult->similarity ?? 0.0, 3)],
                'with' => ['level' => $withResult->level, 'similarity' => round($withResult->similarity ?? 0.0, 3)],
                'a_id' => $idX, 'b_id' => $idY,
                'a_label' => $idX !== null ? $with->gazetteer?->label($idX) : null, 'b_label' => $idY !== null ? $with->gazetteer?->label($idY) : null,
            ];
        }
        if (Coerce::str($input->getOption('format')) === 'json') {
            $output->writeln(json_encode(['gazetteer' => $with->gazetteer !== null, 'pairs' => $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return Command::SUCCESS;
        }
        if ($with->gazetteer === null) {
            $io->note('No gazetteer found (no <locale>.places.csv in the gazetteer paths): both columns are the same.');
        }
        $io->table(['A', 'B', 'without', 'with', 'ids'], array_map(static fn(array $r): array => [
            $r['a'], $r['b'], $r['without']['level'] . ' (' . $r['without']['similarity'] . ')', $r['with']['level'] . ' (' . $r['with']['similarity'] . ')', ($r['a_id'] ?? '-') . ' / ' . ($r['b_id'] ?? '-'),
        ], $rows));

        return Command::SUCCESS;
    }

    /** @return list<string> */
    private function profileLocales(): array
    {
        $locales = [];
        foreach ($this->profiles?->all() ?? [] as $profile) {
            array_push($locales, ...$profile->locales);
        }

        return $locales === [] ? ['hu', 'en'] : array_values(array_unique($locales));
    }
}
