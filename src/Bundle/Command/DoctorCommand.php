<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Bridge\Doctrine\SchemaAssetFilter;
use Fuzzphony\Bundle\EasyAdmin\AdminIndexes;
use Fuzzphony\Bundle\EasyAdmin\VersionCheck;
use Fuzzphony\Bundle\Registry\RegistryFactory;
use Fuzzphony\Core\Definition\SyncMode;
use Fuzzphony\Core\Fuzzphony;
use Fuzzphony\Core\Inspection\Check;
use Fuzzphony\Core\Inspection\CheckStatus;
use Fuzzphony\Core\Inspection\InspectionReport;
use Fuzzphony\Core\Inspection\InspectOptions;
use Fuzzphony\Core\Support\ErrorSummary;
use Fuzzphony\Engine\Postgres\Freshness;
use Fuzzphony\Engine\Postgres\IndexFreshness;
use Fuzzphony\Engine\Postgres\Inspection\DatabaseLocaleCheck;
use Fuzzphony\Engine\Postgres\Inspection\PrivilegeCheck;
use Fuzzphony\Engine\Postgres\Inspection\ServerBuildCheck;
use Fuzzphony\Engine\Postgres\Inspection\ServerVersion;
use Fuzzphony\Engine\Postgres\PostgresEngine;
use Fuzzphony\RecordLinkage\Doctor\LinkageDoctor;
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

/** @internal The fuzzphony:doctor console command; its CLI is public, the class is not. */
#[AsCommand(name: 'fuzzphony:doctor', description: 'Check that the database matches the index definitions, with fixes')]
final class DoctorCommand extends Command
{
    public function __construct(
        private readonly Fuzzphony $fuzzphony,
        /** The application's own DBAL schema_filter on Fuzzphony's connection; null = Fuzzphony's filter is in place. */
        private readonly ?string $applicationSchemaFilter = null,
        /** Fuzzphony's schema, whose tables that filter must hide. */
        private readonly string $schema = 'public',
        /** Whether fuzzphony.authorization is on: a field with `granted` is an error without it. */
        private readonly bool $authorizationEnabled = true,
        /** The check of the roles' privileges (docs/roles.md); null = not checked. */
        private readonly ?PrivilegeCheck $privileges = null,
        /** The record-linkage checks of the profiles on an index; null = linkage is not configured. */
        private readonly ?LinkageDoctor $linkage = null,
        /** The musl-build hint (docs/benchmarks.md); null = not checked. */
        private readonly ?ServerBuildCheck $serverBuild = null,
        /** The database-locale warning (docs/production.md); null = not checked. */
        private readonly ?DatabaseLocaleCheck $databaseLocale = null,
        /** The installed EasyAdmin; null = the EasyAdmin bridge is off. */
        private readonly ?string $easyAdmin = null,
        /** The state of the indexes of the EasyAdmin bridge; set together with $easyAdmin. */
        private readonly ?IndexFreshness $adminFreshness = null,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('index', InputArgument::OPTIONAL, 'Only this index (default: all)')
            ->addOption('deep', null, InputOption::VALUE_NONE, 'Exact row counts instead of planner estimates (slower)')
            ->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'Exit with a failure code when a check of this severity or worse exists: error (default) or warning (useful in CI)', 'error', ['error', 'warning'])
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Same as --fail-on=warning')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text (default) or prometheus', 'text')
            ->setHelp('Exit code 0 = healthy, 1 = errors (or warnings with --fail-on=warning). Run it in CI after migrations.');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->fuzzphony->registry()->all() === []) {
            new SymfonyStyle($input, $output)->writeln(IndexArgument::NONE);

            return Command::SUCCESS;
        }
        $io = new SymfonyStyle($input, $output);
        $failOn = $input->getOption('fail-on');
        if (!in_array($failOn, ['error', 'warning'], true)) {
            $io->error(sprintf('--fail-on must be "error" or "warning", got "%s".', is_scalar($failOn) ? (string) $failOn : ''));

            return Command::INVALID;
        }
        $engine = $this->fuzzphony->engine();
        $problem = $engine instanceof PostgresEngine ? ServerVersion::problem($engine->connection()) : null;
        if ($problem !== null) {
            $io->error($problem . '.');

            return Command::FAILURE;
        }
        $failOnWarning = $failOn === 'warning' || $input->getOption('strict') === true;
        $options = new InspectOptions(deep: $input->getOption('deep') === true);
        $worst = CheckStatus::Ok;
        $format = $input->getOption('format');
        $checkLines = [];
        $queueLines = [];

        foreach (IndexArgument::resolve($this->fuzzphony, $input) as $index) {
            $admin = str_starts_with($index->name, AdminIndexes::PREFIX) ? $this->adminFreshness?->state($index) : null;
            // the list works without its index, only slower and without typing mistakes: a warning, and nothing else about it matters yet
            $missing = $admin === Freshness::NotApplied || $admin === Freshness::NotFilled;
            $denied = false;
            try {
                $report = $missing
                    ? new InspectionReport($index->name, [Check::warning('EasyAdmin search', sprintf('EasyAdmin\'s own search answers this list: %s', $admin->value ?? ''), 'bin/console fuzzphony:easyadmin --apply')])
                    : $this->fuzzphony->engine()->inspect($index, $options);
            } catch (\Throwable $e) {
                if (!ErrorSummary::denied($e)) {
                    throw $e;
                }
                // the checks read the index and its source; without the rights to do so the privileges are what there is to tell
                $denied = true;
                $report = new InspectionReport($index->name, [Check::error('Access', 'The database user of the doctor may not read everything it checks.', 'give it the rights "Privileges" names, or run the doctor as the admin role (docs/roles.md)')]);
            }
            if (!$this->authorizationEnabled && $index->hasGrantedField()) {
                $report = new InspectionReport($report->index, [...$report->checks, Check::error('Authorization', RegistryFactory::GRANTED_WITHOUT_AUTHORIZATION, 'set fuzzphony.authorization.enabled: true')]);
            }
            $composite = CompositeKeyChecks::of($index, array_values($this->fuzzphony->registry()->all()));
            if ($composite !== []) {
                $report = new InspectionReport($report->index, [...$report->checks, ...$composite]);
            }
            if ($this->privileges !== null && !$missing) {
                $report = new InspectionReport($report->index, [...$report->checks, $this->privileges->check($index)]);
            }
            $linkage = $denied ? [] : $this->linkage?->checks($index) ?? [];
            if ($linkage !== []) {
                $report = new InspectionReport($report->index, [...$report->checks, ...$linkage]);
            }
            if ($this->databaseLocale !== null) {
                $report = new InspectionReport($report->index, [...$report->checks, $this->databaseLocale->check()]);
            }
            if ($this->easyAdmin !== null && str_starts_with($index->name, AdminIndexes::PREFIX)) {
                $report = new InspectionReport($report->index, [...$report->checks, VersionCheck::of($this->easyAdmin)]);
            }
            if ($this->serverBuild !== null) {
                $report = new InspectionReport($report->index, [...$report->checks, $this->serverBuild->check()]);
            }
            if ($format === 'prometheus') {
                $queueCheckOk = !$missing && !$denied;
                foreach ($report->checks as $check) {
                    $checkLines[] = sprintf('fuzzphony_doctor_check{index="%s",check="%s"} %d', self::label($index->name), self::label($check->name), $check->status === CheckStatus::Ok ? 1 : 0);
                    if ($check->name === 'Sync queue' && $check->status === CheckStatus::Error) {
                        $queueCheckOk = false;
                    }
                }
                // Skip it rather than call queueSize() against a table the check just reported
                // missing: the snapshot exists to surface that outage, not crash reporting it.
                if ($index->sync === SyncMode::Queue && $queueCheckOk) {
                    $queueLines[] = sprintf('fuzzphony_queue_depth{index="%s"} %d', self::label($index->name), $this->fuzzphony->engine()->queueSize($index));
                }
            } else {
                $origin = $this->fuzzphony->registry()->origin($index->name);
                $io->section(sprintf('Index "%s"%s', $index->name, $origin === null ? '' : ' (' . $origin . ')'));
                $rows = [];
                foreach ($report->checks as $check) {
                    $rows[] = [
                        match ($check->status) {
                            CheckStatus::Ok => '<info>✔</info>',
                            CheckStatus::Warning => '<comment>!</comment>',
                            CheckStatus::Error => '<error>✘</error>',
                            CheckStatus::Skipped => '-',
                        },
                        $check->name,
                        $check->message,
                    ];
                }
                $io->table(['', 'Check', 'Result'], $rows);
                foreach ($report->problems() as $problem) {
                    if ($problem->fix !== null) {
                        $io->writeln(sprintf(' <comment>Fix for "%s":</comment> %s', $problem->name, $problem->fix));
                    }
                }
            }
            $worst = match (true) {
                $report->status() === CheckStatus::Error => CheckStatus::Error,
                $report->status() === CheckStatus::Warning && $worst === CheckStatus::Ok => CheckStatus::Warning,
                default => $worst,
            };
        }

        if ($format !== 'prometheus' && $this->applicationSchemaFilter !== null && SchemaAssetFilter::letsThrough($this->applicationSchemaFilter, $this->schema)) {
            $io->section('Doctrine schema filter');
            $io->writeln(sprintf(
                ' <comment>!</comment> Your DBAL connection\'s schema_filter %s lets Fuzzphony\'s tables through, so "doctrine:migrations:diff" will propose dropping them. Merge Fuzzphony\'s filter into yours: %s',
                OutputFormatter::escape($this->applicationSchemaFilter),
                SchemaAssetFilter::regex($this->schema),
            ));
            $worst = $worst === CheckStatus::Ok ? CheckStatus::Warning : $worst;
        }

        if ($format === 'prometheus') {
            // Each metric family once, HELP and TYPE first, all its samples together (Prometheus text format).
            $lines = [];
            if ($checkLines !== []) {
                $lines = ['# HELP fuzzphony_doctor_check Doctor check result per index: 1 = ok, 0 = not ok.', '# TYPE fuzzphony_doctor_check gauge', ...$checkLines];
            }
            if ($queueLines !== []) {
                $lines = [...$lines, '# HELP fuzzphony_queue_depth Pending jobs in the sync queue per queue-mode index.', '# TYPE fuzzphony_queue_depth gauge', ...$queueLines];
            }
            $output->writeln($lines, OutputInterface::OUTPUT_RAW);

            return $worst === CheckStatus::Error || ($failOnWarning && $worst === CheckStatus::Warning) ? Command::FAILURE : Command::SUCCESS;
        }

        match ($worst) {
            CheckStatus::Error => $io->error('Problems found; see the fixes above.'),
            CheckStatus::Warning => $io->warning('Healthy, with warnings.'),
            default => $io->success('All checks passed.'),
        };

        return $worst === CheckStatus::Error || ($failOnWarning && $worst === CheckStatus::Warning) ? Command::FAILURE : Command::SUCCESS;
    }

    #[\Override]
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('index')) {
            $suggestions->suggestValues(IndexArgument::names($this->fuzzphony));
        }
    }

    /** A label value in the Prometheus text format: backslash, double quote and newline are escaped. */
    private static function label(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }
}
