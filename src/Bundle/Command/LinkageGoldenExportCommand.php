<?php

declare(strict_types=1);

namespace Fuzzphony\Bundle\Command;

use Fuzzphony\Core\Exception\FuzzphonyException;
use Fuzzphony\Core\Support\Coerce;
use Fuzzphony\RecordLinkage\Golden\GoldenRecord;
use Fuzzphony\RecordLinkage\Linker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal (experimental) fuzzphony:linkage:golden:export: streams the golden records of a profile (and tenant) as CSV (one row per cluster and field) or
 * JSON lines (one object per cluster), one cluster in memory at a time, to stdout. Erased keys are in no cluster, so they are not in the export.
 * An operator tool: it runs as system on the admin connection and shows every field.
 */
#[AsCommand(name: 'fuzzphony:linkage:golden:export', description: '(experimental) Stream the golden records of a profile as CSV or JSON lines')]
final class LinkageGoldenExportCommand extends Command
{
    public const string NAME = 'fuzzphony:linkage:golden:export';

    public function __construct(private readonly Linker $linker)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::REQUIRED, 'Linkage profile name (with dedupe.golden: true)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'csv (one row per cluster and field) or jsonl (one object per cluster)', 'csv')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant (a tenant-scoped index needs it)')
            ->addOption('cluster', null, InputOption::VALUE_REQUIRED, 'Only this cluster id')
            ->addOption('field', 'f', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this field (repeatable)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        $cluster = $input->getOption('cluster');
        $tenant = $input->getOption('tenant');
        $fields = array_values(array_map(Coerce::str(...), (array) $input->getOption('field')));
        $io = new SymfonyStyle($input, $output);
        if (!in_array($format, ['csv', 'jsonl'], true)) {
            $io->error('--format must be csv or jsonl.');

            return Command::FAILURE;
        }
        if (is_string($cluster) && !ctype_digit($cluster)) {
            $io->error('--cluster takes a cluster id (digits).');

            return Command::FAILURE;
        }
        try {
            $query = $this->linker->profile(Coerce::str($input->getArgument('profile')))->asSystem()->unlogged()->viaCommand(self::NAME);
            $query = is_string($tenant) ? $query->forTenant($tenant) : $query;
            $want = $fields === [] ? null : $fields;
            $records = is_string($cluster) ? (static function (?GoldenRecord $r): \Generator {
                if ($r !== null) {
                    yield $r;
                }
            })($query->goldenOfCluster((int) $cluster, $want)) : $query->goldenExport($want);
            $out = $output instanceof \Symfony\Component\Console\Output\StreamOutput ? $output->getStream() : fopen('php://output', 'wb');
            if ($out === false) {
                throw new \RuntimeException('Cannot open the output stream.');
            }
            if ($format === 'csv') {
                fputcsv($out, ['cluster_id', 'size', 'field', 'value', 'source_key', 'rule', 'candidates', 'at'], ',', '"', '');
            }
            foreach ($records as $record) {
                if ($format === 'jsonl') {
                    fwrite($out, json_encode($record, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n");
                    continue;
                }
                foreach ($record->fields as $name => $f) {
                    fputcsv($out, [$record->clusterId, $record->size, $name, self::cell((string) $f->value), (string) $f->sourceKey, $f->rule, $f->candidates, $f->at ?? ''], ',', '"', '');
                }
            }
        } catch (\InvalidArgumentException|FuzzphonyException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /** A value a spreadsheet would run as a formula gets a leading apostrophe (CSV injection). */
    private static function cell(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }
}
