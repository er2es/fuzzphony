<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\SearchRefused;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Linker;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) The fuzzphony:linkage:subject console command: what linkage holds about one key (GDPR access, portability),
 * as tables or JSON. Runs as system (an operator tool, like fuzzphony:linkage:decide); keys and level names only, never a value.
 */
#[AsCommand(name: self::NAME, description: '(experimental) Report what record linkage holds about a key (GDPR subject access)')]
final class LinkageSubjectCommand extends Command
{
    use ConsoleVocabulary;

    public const string NAME = 'fuzzphony:linkage:subject';

    public function __construct(private readonly Linker $linker)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe)')
            ->addArgument('key', InputArgument::REQUIRED, 'The key of the row (a composite key encoded)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output: text (default) or json (review the member and pair keys before handing the report out)', 'text')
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
            $report = $query->subjectReport(Coerce::str($input->getArgument('key')));
        } catch (InvalidArgumentException|SearchRefused $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if (self::wantsJson($input, $output)) {
            $output->writeln(json_encode($report, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        $e = static fn(int|string|null $v): string => OutputFormatter::escape((string) $v);
        $fields = static fn(array $f): string => implode(', ', array_map(static fn(int|string $k, mixed $v): string => $k . '=' . Coerce::str($v), array_keys($f), $f));
        $io->title(sprintf('Linkage "%s", key %s', $report->profile, $e($report->key)));
        $io->writeln($report->erased === null ? 'Block list: not listed.' : sprintf('Block list: %s since %s.', $report->erased['reason'], $report->erased['at']));
        $io->writeln($report->cluster === null ? 'Cluster: none.' : sprintf('Cluster %d: %s', $report->cluster->clusterId, implode(', ', array_map($e, $report->cluster->members))));
        $io->section('Pairs (last completed run)');
        $io->table(['other', 'P', 'verdict', 'fields'], array_map(static fn(array $p): array => [$e($p['other']), sprintf('%.4f', $p['probability']), $p['verdict'], $fields($p['fields'])], $report->pairs));
        $io->section('Review');
        $io->table(['other', 'P', 'previous', 'fields'], array_map(static fn(array $p): array => [$e($p['other']), $p['probability'] === null ? '-' : sprintf('%.4f', $p['probability']), $p['previous'] ?? '-', $fields($p['fields'])], $report->review));
        $io->section('Decisions');
        $io->table(['other', 'decision', 'at', 'actor', 'note'], array_map(static fn(array $d): array => [$e($d['other']), $d['decision'], $d['decided_at'], $e($d['actor']), $d['has_note'] ? 'yes (not shown)' : '-'], $report->decisions));
        $io->section('Audit');
        $io->table(['seq', 'at', 'action', 'other', 'decision', 'previous', 'actor', 'via'], array_map(static fn(array $a): array => [$a['seq'], $a['at'], $a['action'], $e($a['other']), $a['decision'] ?? '-', $a['previous'] ?? '-', $e($a['actor']), $a['via']], $report->audit));
        if ($report->overrides !== []) {
            $io->section('Golden record overrides');
            $io->table(['field', 'actor', 'at'], array_map(static fn(array $o): array => [$o['field'], $e($o['actor']), $o['at']], $report->overrides));
        }
        if ($report->membership !== []) {
            $io->section('Membership trail');
            $io->table(['seq', 'at', 'action', 'cluster', 'other', 'P', 'event'], array_map(static fn(array $m): array => [$m['seq'], $m['at'], $m['action'], $m['cluster_id'] ?? '-', $e($m['other']), $m['probability'] === null ? '-' : sprintf('%.4f', $m['probability']), $m['event']], $report->membership));
        }
        if ($report->ledger !== null) {
            $io->writeln(sprintf('Incremental ledger: seen %s%s.', $report->ledger['seen_at'], $report->ledger['pending'] ? ', waiting to be processed' : ''));
        }

        return Command::SUCCESS;
    }
}
