<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Stands in for the command of DoctrineMigrationsBundle: its name and the options that decide whether it changes anything. */
#[AsCommand('doctrine:migrations:migrate')]
final class MigrateCommand extends Command
{
    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE)
            ->addOption('write-sql', null, InputOption::VALUE_OPTIONAL, default: false)
            ->addOption('fail', null, InputOption::VALUE_NONE);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $input->getOption('fail') === true ? self::FAILURE : self::SUCCESS;
    }
}
