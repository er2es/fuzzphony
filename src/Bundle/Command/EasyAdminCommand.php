<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Bundle\EasyAdmin\AdminIndex;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexes;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexSetup;
use Fuzzphony\Bundle\EasyAdmin\VersionCheck;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Engine\Postgres\Freshness;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal The fuzzphony:easyadmin console command: which admin lists Fuzzphony searches, which it does not and why; --apply prepares them. */
#[AsCommand(name: 'fuzzphony:easyadmin', description: 'Show which EasyAdmin lists are searched by Fuzzphony and what they are missing; --apply creates and fills their indexes')]
final class EasyAdminCommand extends Command
{
    public function __construct(
        private readonly AdminIndexes $indexes,
        private readonly AdminIndexSetup $setup,
        private readonly IndexFreshness $freshness,
        private readonly string $version = '',
        /** false = fuzzphony.easyadmin is off; the command only removes what is left */
        private readonly bool $enabled = true,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Create, update and fill the indexes that need it, and remove those no list uses any more')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text (default) or json', 'text');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $json = $input->getOption('format') === 'json';
        $done = $input->getOption('apply') === true ? $this->setup->run(report: $json ? null : static fn(string $line) => $io->writeln(OutputFormatter::escape($line))) : [];
        $lists = array_values(array_map($this->describe(...), $this->indexes->all()));
        if ($json) {
            $output->writeln(json_encode(['lists' => $lists, 'done' => $done], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        } else {
            $version = VersionCheck::of($this->version);
            if ($version->status === CheckStatus::Warning) {
                $io->warning($version->message . ' ' . $version->fix);
            }
            if ($lists === []) {
                $io->writeln($this->enabled ? 'No EasyAdmin CRUD controller was found.' : 'fuzzphony.easyadmin is off: every list uses EasyAdmin\'s own search. --apply removes the indexes that are left.');
            }
            foreach ($lists as $list) {
                $io->definitionList($list['entity'], ['controller' => implode("\n", $list['controllers'])], ['index' => $list['index'] ?? '-'], ['fields' => implode(', ', $list['fields'])], ['state' => $list['state'] . ($list['waiting'] === 0 ? '' : sprintf(', %d change%s waiting', $list['waiting'], $list['waiting'] === 1 ? ' is' : 's are'))]);
            }
        }

        return array_any($done, static fn(string $line): bool => str_contains($line, AdminIndexSetup::FAILED)) ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return array{entity: string, controllers: list<string>, index: string|null, fields: list<string>, state: string, waiting: int} */
    private function describe(AdminIndex $admin): array
    {
        return [
            'entity' => $admin->entity,
            'controllers' => $admin->controllers,
            'index' => $admin->index?->name,
            'fields' => array_keys($admin->fields),
            'state' => $admin->index === null ? 'EasyAdmin\'s own search: ' . $admin->skipped : $this->state($admin),
            'waiting' => $admin->index === null ? 0 : $this->freshness->waiting($admin->index),
        ];
    }

    private function state(AdminIndex $admin): string
    {
        $state = $admin->index === null ? Freshness::NotApplied : $this->freshness->state($admin->index);

        return in_array($state, [Freshness::NotApplied, Freshness::NotFilled], true) ? 'not set up: run bin/console fuzzphony:easyadmin --apply' : $state->value;
    }
}
