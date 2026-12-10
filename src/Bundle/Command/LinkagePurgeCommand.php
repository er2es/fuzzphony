<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\RecordLinkage\Privacy\LinkagePrivacy;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) The fuzzphony:linkage:purge console command: the retention purge of `fuzzphony.linkage.retention` now (the
 * worker runs it daily), for one profile or every profile with dedupe. Counts only.
 */
#[AsCommand(name: self::NAME, description: '(experimental) Delete record-linkage rows past their retention (audit log, orphan decisions, review entries)')]
final class LinkagePurgeCommand extends Command
{
    public const string NAME = 'fuzzphony:linkage:purge';

    public function __construct(private readonly LinkagePrivacy $privacy)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::OPTIONAL, 'Linkage profile name (default: every profile with dedupe)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print what would be deleted; change nothing');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profile = $input->getArgument('profile');
        $dry = $input->getOption('dry-run') === true;
        try {
            $purged = $this->privacy->purge(is_string($profile) ? $profile : null, $dry);
        } catch (InvalidArgumentException|FuzzphonyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        foreach ($purged as $one) {
            $io->writeln(sprintf('"%s"%s: %s', $one['profile'], $one['tenant'] === '' ? '' : ' (' . $one['tenant'] . ')', implode(', ', array_map(static fn(string $k, int $v): string => sprintf('%d %s', $v, str_replace('_', ' ', $k)), array_keys($one['counts']), $one['counts']))));
        }
        $io->success(($dry ? 'Dry run: nothing was changed. ' : '') . ($purged === [] ? 'Nothing past its retention.' : 'Purged.'));

        return Command::SUCCESS;
    }
}
