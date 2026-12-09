<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Linker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) fuzzphony:linkage:why: why a row is in its cluster (incremental profiles): the steps of its membership with the deciding edge. Keys and
 * numbers only, as system on the admin connection.
 */
#[AsCommand(name: 'fuzzphony:linkage:why', description: '(experimental) Why a row is in its cluster: the membership steps of an incremental profile')]
final class LinkageWhyCommand extends Command
{
    use ConsoleVocabulary;

    public const string NAME = 'fuzzphony:linkage:why';

    public function __construct(private readonly Linker $linker)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe.incremental: true)')
            ->addArgument('key', InputArgument::REQUIRED, 'The key of the row (a composite key encoded)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (the trail)', 'text')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Alias of --format=json');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tenant = $input->getOption('tenant');
        try {
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->asSystem()->unlogged()->viaCommand(self::NAME);
            $query = is_string($tenant) ? $query->forTenant($tenant) : $query;
            $trail = $query->whyClustered(Coerce::str($input->getArgument('key')));
        } catch (\InvalidArgumentException|\Fuzzphony\Core\Exception\FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($trail, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        if ($trail->steps === []) {
            $io->writeln('No incremental step: the row only ever was in batch clusters (see fuzzphony:linkage:subject for its pairs).');

            return Command::SUCCESS;
        }
        $e = static fn(int|string|null $v): string => OutputFormatter::escape((string) $v);
        $io->table(['seq', 'at', 'action', 'cluster', 'event', 'other', 'P', 'weights', 'origin'], array_map(
            static fn($s): array => [$s->seq, $s->at, $s->action, $s->clusterId ?? '-', $s->event, $e($s->other), $s->probability === null ? '-' : sprintf('%.4f', $s->probability), $s->weightsVersion ?? '-', $s->origin],
            $trail->steps,
        ));

        return Command::SUCCESS;
    }
}
